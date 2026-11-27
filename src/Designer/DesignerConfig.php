<?php

declare(strict_types=1);

namespace FlowDesigner\Designer;

use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Model\Definition;
use FlowDesigner\Model\Instance;
use FlowDesigner\Run\RunMap;
use FlowDesigner\Support\Labels;
use FlowDesigner\Support\Texts;
use FlowDesigner\Support\Translator;

/**
 * The JSON the browser components need. Print it into the page and mount the component:
 *
 *   <div id="flow-designer"></div>
 *   <script type="application/json" id="flow-designer-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
 *   <script src="/vendor/flow-designer/flow-designer.js"></script>   (mounts itself)
 *
 *   $config = (new DesignerConfig($catalog, $config, $translator))->designer($draft, $tenant, 'uk', [
 *       'save' => '/processes/hiring/save', 'publish' => '/processes/hiring/publish', 'back' => '/processes', 'people' => '/people/search',
 *   ], publishedVersion: 3, headers: ['X-CSRF-TOKEN' => $csrf]);
 */
final class DesignerConfig
{
    private Texts $texts;

    private Labels $labels;

    public function __construct(private readonly Catalog $catalog, private readonly Config $config, private readonly Translator $translator = new Translator())
    {
        $this->texts = new Texts($config, $translator);
        $this->labels = new Labels($catalog, $config, $translator);
    }

    /**
     * @param array{save?: string, publish?: string, discard?: string, back?: string, people?: string} $urls
     * @param array<string, string> $headers Extra request headers for save/publish (CSRF token…)
     * @param array<string, mixed> $extra Anything else your own scripts need (passed as "extra")
     * @return array<string, mixed>
     */
    public function designer(Definition $draft, string $tenant, ?string $locale = null, array $urls = [], ?int $publishedVersion = null,
        array $headers = [], bool $readOnly = false, array $extra = []): array
    {
        $locale ??= $this->config->locale;

        return [
            'locale' => $locale,
            'locales' => $this->config->locales,
            'revision' => $draft->revision,
            'readOnly' => $readOnly,
            'process' => [
                'key' => $draft->key,
                'name' => is_array($draft->name) ? $draft->name : [$locale => $this->texts->of($draft->name, [], $locale)],
                'description' => is_array($draft->description) ? $draft->description : ($draft->description ? [$locale => $this->texts->of($draft->description, [], $locale)] : []),
                'trigger' => $draft->trigger,
                'graph' => $draft->graph,
                'published_version' => $publishedVersion,
                'updated' => $draft->updatedAt !== null ? $this->labels->date($draft->updatedAt) : null,
                'updated_by' => $draft->updatedName,
            ],
            'catalog' => $this->catalog($tenant, $locale, $draft->key),
            'urls' => array_filter($urls, static fn ($u) => is_string($u) && $u !== ''),
            'headers' => $headers,
            't' => $this->translator->section('designer', $locale),
            'extra' => $extra,
        ];
    }

    /**
     * The catalog part of the designer config (also useful for your own forms).
     *
     * @return array<string, mixed>
     */
    public function catalog(string $tenant, ?string $locale = null, ?string $self = null): array
    {
        $locale ??= $this->config->locale;
        $of = fn ($v) => $this->texts->of($v, [], $locale);
        $actions = $this->catalog->actions()->catalog($tenant, $locale);
        $outcomes = [];
        foreach ($this->catalog->events() as $key => $event) {
            $outcomes[$key] = $of($event['label']);
        }
        foreach ($actions as $action) {
            $outcomes += (array) ($action['outcomes'] ?? []);
        }
        $outcomes = array_replace($outcomes, $this->translator->section('outcome', $locale), array_map($of, $this->catalog->outcomes()));

        return [
            'events' => array_values(array_map(static fn (string $key, array $e) => ['key' => $key, 'label' => $of($e['label'])],
                array_keys($this->catalog->events()), $this->catalog->events())),
            'anyEvent' => $this->catalog->allowsAnyEvent(),
            'selectors' => array_values(array_map(static fn (string $key, array $s) => [
                'key' => $key, 'type' => $s['type'], 'label' => $of($s['label']), 'short' => $s['short'] !== null ? $of($s['short']) : null, 'queue' => $s['queue'],
                'options' => array_map(static fn (array $o) => ['value' => (string) $o['value'], 'label' => $of($o['label'])], $s['options']),
            ], array_keys($this->catalog->selectors()), $this->catalog->selectors())),
            'channels' => array_values(array_map(static fn (string $key, $label) => ['key' => $key, 'label' => $of($label)],
                array_keys($this->catalog->channels()), $this->catalog->channels())),
            'outcomes' => $outcomes,
            'operators' => $this->translator->section('designer', $locale)['operators'] ?? [],
            'paths' => $this->catalog->conditionPaths(),
            'processes' => array_values(array_filter($this->catalog->processesFor($tenant), static fn (array $p) => $p['key'] !== $self)),
            'actions' => $actions,
        ];
    }

    /**
     * Config of the run view (FlowDesigner.mountRun): the schema with the state of each step.
     *
     * @param array{retry?: string, child?: string} $urls retry: URL to POST "retry action" ({node} is replaced); child: link to a subprocess run ({id})
     * @return array<string, mixed>
     */
    public function run(Instance $instance, RunMap $map, ?string $locale = null, array $urls = [], array $headers = []): array
    {
        $locale ??= $this->config->locale;
        $state = $map->build($instance, $locale, withLog: false);
        $graph = $state['graph'];
        unset($state['graph']);
        // Only what drawing needs: the browser gets no step settings (who, texts of tasks, action parameters), names are already translated.
        $nodes = [];
        foreach ((array) ($graph['nodes'] ?? []) as $id => $node) {
            if (is_array($node)) {
                $nodes[(string) $id] = array_filter(['type' => (string) ($node['type'] ?? 'task'), 'kind' => $node['kind'] ?? null,
                    'name' => $this->texts->of($node['name'] ?? '', [], $locale), 'ui' => $node['ui'] ?? null], static fn ($v) => $v !== null);
            }
        }
        $edges = array_map(static fn (array $e) => array_filter(['from' => (string) ($e['from'] ?? ''), 'to' => (string) ($e['to'] ?? ''), 'on' => $e['on'] ?? null],
            static fn ($v) => $v !== null), array_values(array_filter((array) ($graph['edges'] ?? []), 'is_array')));

        return [
            'locale' => $locale,
            'graph' => ['nodes' => (object) $nodes, 'edges' => $edges],
            'map' => $state,
            'urls' => array_filter($urls, static fn ($u) => is_string($u) && $u !== ''),
            'headers' => $headers,
            'paused' => $instance->isPaused(),
            't' => ['designer' => $this->translator->section('designer', $locale), 'run' => $this->translator->section('run', $locale),
                'step_status' => $this->translator->section('step_status', $locale)],
        ];
    }

    public function labels(): Labels
    {
        return $this->labels;
    }
}
