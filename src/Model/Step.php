<?php

declare(strict_types=1);

namespace FlowDesigner\Model;

/**
 * One pass of a process through a node. Instant nodes (condition, notify, start…) are written as finished at once;
 * a task, wait, timer, subprocess or system action stays "active" until its outcome is known.
 */
final class Step
{
    public const ACTIVE = 'active';
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';
    public const FAILED = 'failed';

    /**
     * @param list<string> $tasks External keys of the tasks created for this step
     * @param array<string, mixed> $data Step state (attempts, the child process, join counters…)
     */
    public function __construct(
        public ?string $id,
        public string $instanceId,
        public string $node,
        public string $type,
        public string $status = self::ACTIVE,
        public ?string $outcome = null,
        public array $tasks = [],
        public array $data = [],
        public ?\DateTimeImmutable $wakeAt = null,
        public ?\DateTimeImmutable $escalateAt = null,
        public ?\DateTimeImmutable $escalatedAt = null,
        public ?\DateTimeImmutable $startedAt = null,
        public ?\DateTimeImmutable $finishedAt = null,
    ) {
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
