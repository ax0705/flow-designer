<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

/**
 * A task the engine asks your TaskGateway to create.
 *
 * - key: unique and stable ("{prefix}:{instance}:{node}" [+ "~{visit}"] [+ ":{user}"]). Pass it back to Engine::taskFinished().
 * - assignee or queue: one of them is set.
 * - title/description: in the language of the person who started the process; titles/descriptions: the same in every locale
 *   (empty when the text is the same in all languages) — show the task in the reader's language if you can.
 * - kind: "task" (outcomes: done, cancelled) or "approval" (approved, returned, rejected, cancelled).
 */
final class TaskRequest
{
    /**
     * @param array<string, string> $titles
     * @param array<string, string> $descriptions
     * @param list<string> $checklist
     */
    public function __construct(
        public readonly string $tenant,
        public readonly string $key,
        public readonly ?string $assignee,
        public readonly ?string $queue,
        public readonly string $title,
        public readonly string $description = '',
        public readonly array $titles = [],
        public readonly array $descriptions = [],
        public readonly string $kind = 'task',
        public readonly int $priority = 2,
        public readonly ?\DateTimeImmutable $dueAt = null,
        public readonly ?string $url = null,
        public readonly array $checklist = [],
        public readonly string $instanceId = '',
        public readonly string $processName = '',
        public readonly string $node = '',
        public readonly ?string $subjectType = null,
        public readonly ?string $subjectRef = null,
        public readonly ?string $subjectLabel = null,
    ) {
    }

    public function isApproval(): bool
    {
        return $this->kind === 'approval';
    }
}
