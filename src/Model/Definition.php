<?php

declare(strict_types=1);

namespace FlowDesigner\Model;

/**
 * A process definition: one version of a schema (graph) with its name and start trigger.
 *
 * The graph format is described in docs/en/schema.md:
 *   ['nodes' => ['id' => ['type' => 'task', ...]], 'edges' => [['from' => 'a', 'to' => 'b', 'on' => 'done']]]
 */
final class Definition
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    public const ARCHIVED = 'archived';

    /**
     * @param string|array<string, string> $name Plain text or texts by locale (['en' => 'Hiring', 'uk' => 'Найм'])
     * @param string|array<string, string>|null $description
     * @param array{event?: string, once_per_subject?: bool} $trigger
     * @param array{nodes?: array<string, array<string, mixed>>, edges?: list<array<string, mixed>>} $graph
     * @param array<string, mixed> $meta Anything the host application wants to keep with the definition
     */
    public function __construct(
        public ?string $id,
        public ?string $tenant,
        public string $key,
        public int $version = 1,
        public string|array $name = '',
        public string|array|null $description = null,
        public array $trigger = ['event' => 'manual', 'once_per_subject' => false],
        public array $graph = ['nodes' => [], 'edges' => []],
        public string $status = self::PUBLISHED,
        public int $revision = 0,
        public bool $enabled = true,
        public array $meta = [],
        public ?string $updatedBy = null,
        public ?string $updatedName = null,
        public ?\DateTimeImmutable $updatedAt = null,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public function nodes(): array
    {
        return (array) ($this->graph['nodes'] ?? []);
    }

    /** @return list<array<string, mixed>> */
    public function edges(): array
    {
        return array_values((array) ($this->graph['edges'] ?? []));
    }

    /** @return array<string, mixed>|null */
    public function node(string $id): ?array
    {
        $node = $this->nodes()[$id] ?? null;

        return is_array($node) ? $node : null;
    }

    /** The event that starts the process automatically, or null for manual start. */
    public function triggerEvent(): ?string
    {
        $event = $this->trigger['event'] ?? null;

        return is_string($event) && $event !== '' && $event !== 'manual' ? $event : null;
    }

    public function isManual(): bool
    {
        return $this->triggerEvent() === null;
    }

    public function oncePerSubject(): bool
    {
        return !empty($this->trigger['once_per_subject']);
    }

    /** Id of the "start" node or null. */
    public function startNode(): ?string
    {
        foreach ($this->nodes() as $id => $node) {
            if (($node['type'] ?? '') === 'start') {
                return (string) $id;
            }
        }

        return null;
    }
}
