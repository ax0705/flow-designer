<?php

declare(strict_types=1);

namespace FlowDesigner\Designer;

use FlowDesigner\Contracts\DefinitionStore;
use FlowDesigner\Contracts\Locker;
use FlowDesigner\Contracts\Store;
use FlowDesigner\Locks\NullLocker;
use FlowDesigner\Model\Definition;
use FlowDesigner\Schema;
use FlowDesigner\Support\Texts;
use FlowDesigner\Support\Translator;

/**
 * Authoring processes in the designer: drafts, autosave with conflict detection, publishing, templates.
 * Your controller only checks permissions and passes the request data here.
 *
 *   $definitions = new Definitions($store, $schema, $translator);
 *   $draft = $definitions->create($tenant, 'Hiring', $userId, $userName);              // blank: Start → Task → End
 *   $draft = $definitions->openDraft($tenant, $key, $userId, $userName);               // draft of the published version
 *   $reply = $definitions->save($tenant, $key, $requestJson, $userId, $userName);      // ['status' => 200|409|422|404, …] → JSON
 *   $reply = $definitions->publish($tenant, $key, $userId, $userName);
 *
 * Each reply has 'status' (HTTP code for your response) and the body fields.
 */
final class Definitions
{
    public const MAX_JSON = 400_000;

    private Texts $texts;

    public function __construct(
        private readonly Store&DefinitionStore $store,
        private readonly Schema $schema,
        private readonly Translator $translator = new Translator(),
        private readonly Locker $locker = new NullLocker(),
    ) {
        $this->texts = new Texts($schema->config(), $translator);
    }

    /** A new draft with a free key: blank schema, or a copy of $template (a Definition or a graph array). */
    public function create(string $tenant, string|array $name, ?string $userId = null, ?string $userName = null, Definition|array|null $template = null, ?string $key = null, ?string $locale = null): Definition
    {
        $locale ??= $this->schema->config()->locale;
        $key ??= $this->freeKey($tenant);
        if (!preg_match(Schema::PROCESS_KEY, $key)) {
            throw new \InvalidArgumentException('Process key: 2–64 lowercase letters, digits, underscore.');
        }
        $graph = match (true) {
            $template instanceof Definition => $this->editable($template->graph),
            is_array($template) => $this->editable($template),
            default => $this->blank($locale),
        };
        $draft = new Definition(
            id: null, tenant: $tenant, key: $key, version: 1, name: is_array($name) ? $this->cleanTexts($name, 120) : [$locale => mb_substr(trim(strip_tags($name)), 0, 120)],
            description: $template instanceof Definition ? $this->toTexts($template->description) : null,
            trigger: $template instanceof Definition ? $this->schema->trigger($template->trigger) : ['event' => 'manual', 'once_per_subject' => false],
            graph: $this->schema->normalize($graph), status: Definition::DRAFT, revision: 1, updatedBy: $userId, updatedName: $userName,
        );
        $this->store->saveDraft($draft);

        return $draft;
    }

    /** The draft of a process; if there is none, a new draft from its current version (own or shared). Null — no such process. */
    public function openDraft(string $tenant, string $key, ?string $userId = null, ?string $userName = null): ?Definition
    {
        $draft = $this->store->draft($tenant, $key);
        if ($draft !== null) {
            return $draft;
        }
        $base = $this->store->findDefinition($tenant, $key) ?? $this->store->latestPublished($tenant, $key);
        if ($base === null) {
            return null;
        }
        $draft = new Definition(
            id: null, tenant: $tenant, key: $key, version: $base->version, name: $this->toTexts($base->name) ?: [$this->schema->config()->locale => $key],
            description: $this->toTexts($base->description), trigger: $this->schema->trigger($base->trigger),
            graph: $this->schema->normalize($this->editable($base->graph)), status: Definition::DRAFT, revision: 1,
            enabled: $base->enabled, meta: $base->meta, updatedBy: $userId, updatedName: $userName,
        );
        $this->store->saveDraft($draft);

        return $draft;
    }

    /**
     * Autosave from the designer. $payload: {revision, force?, name?, description?, trigger?, graph}.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(string $tenant, string $key, array $payload, ?string $userId = null, ?string $userName = null): array
    {
        if (!isset($payload['graph']) || !is_array($payload['graph'])) {
            return ['status' => 422, 'error' => 'invalid', 'message' => $this->translator->get('designer.errors.invalid')];
        }
        if (strlen((string) json_encode($payload['graph'])) > self::MAX_JSON) {
            return ['status' => 422, 'error' => 'too_big', 'message' => $this->translator->get('designer.errors.too_big', [], $this->schema->config()->locale)];
        }
        $reply = null;
        $this->locker->run('flow-designer:' . $tenant . ':' . $key, function () use ($tenant, $key, $payload, $userId, $userName, &$reply): void {
            $draft = $this->store->draft($tenant, $key);
            if ($draft === null) {
                $reply = ['status' => 404, 'error' => 'not_found', 'message' => $this->translator->get('designer.errors.not_found', [], $this->schema->config()->locale)];

                return;
            }
            if (empty($payload['force']) && (int) ($payload['revision'] ?? -1) !== $draft->revision) {
                $reply = ['status' => 409, 'error' => 'conflict', 'revision' => $draft->revision,
                    'message' => $this->translator->get('designer.errors.conflict', ['name' => (string) $draft->updatedName], $this->schema->config()->locale)];

                return;
            }
            $draft->graph = $this->schema->normalize($payload['graph']);
            if (isset($payload['name']) && is_array($payload['name'])) {
                $draft->name = $this->cleanTexts($payload['name'], 120) ?: $draft->name;
            }
            if (array_key_exists('description', $payload)) {
                $draft->description = $this->cleanTexts((array) $payload['description'], 1000);
            }
            if (isset($payload['trigger']) && is_array($payload['trigger'])) {
                $draft->trigger = $this->schema->trigger($payload['trigger']);
            }
            $draft->revision++;
            $draft->updatedBy = $userId;
            $draft->updatedName = $userName !== null ? mb_substr($userName, 0, 160) : null;
            $this->store->saveDraft($draft);
            $reply = ['status' => 200, 'revision' => $draft->revision] + $this->schema->check($draft->graph, $key, $this->subprocessKeys($tenant, $key), $tenant);
        });

        return $reply;
    }

    /** Publish the draft: a new version, the draft is removed. Errors in the schema → 422 with the problems. @return array<string, mixed> */
    public function publish(string $tenant, string $key, ?string $userId = null, ?string $userName = null): array
    {
        $draft = $this->store->draft($tenant, $key);
        if ($draft === null) {
            return ['status' => 404, 'error' => 'not_found', 'message' => $this->translator->get('designer.errors.not_found', [], $this->schema->config()->locale)];
        }
        $graph = $this->schema->normalize($draft->graph);
        $check = $this->schema->check($graph, $key, $this->subprocessKeys($tenant, $key), $tenant);
        if ($check['errors'] !== []) {
            return ['status' => 422, 'error' => 'invalid', 'message' => $this->translator->get('designer.errors.invalid', [], $this->schema->config()->locale)] + $check;
        }
        $definition = clone $draft;
        $definition->graph = $graph;
        $definition->trigger = $this->schema->trigger($draft->trigger);
        $definition->revision = 0;
        $definition->updatedBy = $userId ?? $draft->updatedBy;
        $definition->updatedName = $userName ?? $draft->updatedName;
        $published = $this->store->publish($definition);

        return ['status' => 200, 'ok' => true, 'version' => $published->version, 'definition' => $published] + $check;
    }

    public function discard(string $tenant, string $key): void
    {
        $this->store->deleteDraft($tenant, $key);
    }

    /** A blank schema: Start → Task (assigned to whoever started the process) → End. @return array<string, mixed> */
    public function blank(?string $locale = null): array
    {
        $locale ??= $this->schema->config()->locale;
        $t = fn (string $key) => [$locale => $this->translator->get('designer.blank.' . $key, [], $locale)];

        return [
            'nodes' => [
                'start' => ['type' => 'start', 'name' => $t('start'), 'ui' => ['x' => 0, 'y' => 0]],
                'task_1' => ['type' => 'task', 'kind' => 'task', 'name' => $t('task'), 'title' => $t('task'), 'assignee' => ['actor' => true], 'priority' => 2, 'due_hours' => 24, 'ui' => ['x' => 0, 'y' => 140]],
                'end' => ['type' => 'end', 'name' => $t('end'), 'result' => 'done', 'ui' => ['x' => 0, 'y' => 300]],
            ],
            'edges' => [['from' => 'start', 'to' => 'task_1'], ['from' => 'task_1', 'to' => 'end']],
        ];
    }

    /**
     * A graph written with translation keys ('flow::…', 'app::…') → plain texts in every locale, so people can edit them.
     *
     * @param array<string, mixed> $graph
     * @return array<string, mixed>
     */
    public function editable(array $graph): array
    {
        foreach ((array) ($graph['nodes'] ?? []) as $id => $node) {
            if (!is_array($node)) {
                continue;
            }
            foreach (['name', 'title', 'description', 'body'] as $field) {
                if (isset($node[$field]) && is_string($node[$field])) {
                    $node[$field] = $this->toTexts($node[$field]);
                }
            }
            if (isset($node['checklist']) && is_array($node['checklist'])) {
                $node['checklist'] = array_map(fn ($item) => is_string($item) ? $this->toTexts($item) : $item, $node['checklist']);
            }
            $graph['nodes'][$id] = $node;
        }

        return $graph;
    }

    /** Keys of processes a subprocess step may start. @return list<string> */
    public function subprocessKeys(string $tenant, string $self): array
    {
        $provided = $this->schema->catalog()->processesFor($tenant);
        $keys = $provided !== []
            ? array_map(static fn (array $p) => $p['key'], $provided)
            : array_map(static fn (Definition $d) => $d->key, array_filter($this->store->definitions($tenant), static fn (Definition $d) => $d->status === Definition::PUBLISHED));

        return array_values(array_filter($keys, static fn ($k) => $k !== $self));
    }

    private function freeKey(string $tenant): string
    {
        $alphabet = 'abcdefghijkmnpqrstuvwxyz23456789';
        do {
            $key = 'p_';
            for ($i = 0; $i < 8; $i++) {
                $key .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while ($this->store->draft($tenant, $key) !== null || $this->store->latestPublished($tenant, $key) !== null);

        return $key;
    }

    /** @return array<string, string> */
    private function toTexts(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (is_array($value)) {
            return array_filter(array_map(static fn ($t) => is_scalar($t) ? (string) $t : '', $value), static fn ($t) => $t !== '');
        }
        $all = $this->texts->all($value);
        if (count(array_unique($all)) === 1) {
            return [$this->schema->config()->locales[0] => reset($all)];
        }

        return array_filter($all, static fn ($t) => $t !== '');
    }

    /** @param array<mixed> $value @return array<string, string> */
    private function cleanTexts(array $value, int $max): array
    {
        $out = [];
        foreach ($value as $locale => $text) {
            if (in_array($locale, $this->schema->config()->locales, true) && is_scalar($text)) {
                $clean = mb_substr(trim(strip_tags((string) $text)), 0, $max);
                if ($clean !== '') {
                    $out[$locale] = $clean;
                }
            }
        }

        return $out;
    }
}
