<?php

declare(strict_types=1);

namespace FlowDesigner\Model;

/**
 * A running (or finished) process: which definition version it follows, whom or what it is about (the subject)
 * and its context — the data of the start event ("data"), variables ("vars": who acted last) and the result of the last
 * system action ("last"). Everything the engine needs between requests is stored here and in the steps.
 */
final class Instance
{
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';
    public const FAILED = 'failed';
    public const STATUSES = [self::RUNNING, self::COMPLETED, self::CANCELLED, self::FAILED];

    /** @param array<string, mixed> $context */
    public function __construct(
        public string $id,
        public string $tenant,
        public string $definitionId,
        public string $key,
        public int $version,
        public string $subjectType,
        public string $subjectRef,
        public ?string $subjectLabel = null,
        public ?string $subjectUser = null,
        public string $status = self::RUNNING,
        public ?string $result = null,
        public array $context = [],
        public ?string $startedBy = null,
        public ?string $startedName = null,
        public ?\DateTimeImmutable $startedAt = null,
        public ?\DateTimeImmutable $finishedAt = null,
        public ?\DateTimeImmutable $pausedAt = null,
        public ?string $pausedBy = null,
        public ?string $pausedName = null,
    ) {
    }

    public function isRunning(): bool
    {
        return $this->status === self::RUNNING;
    }

    public function isPaused(): bool
    {
        return $this->isRunning() && $this->pausedAt !== null;
    }

    /** running | paused | completed | cancelled | failed */
    public function displayStatus(): string
    {
        return $this->isPaused() ? 'paused' : $this->status;
    }

    public function subject(): Subject
    {
        return new Subject($this->subjectType, $this->subjectRef, (string) $this->subjectLabel, $this->subjectUser);
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return (array) ($this->context['data'] ?? []);
    }

    /** Parent process (when started by a "subprocess" step): ['id' => …, 'step' => …, 'wait' => bool] or null. */
    public function parent(): ?array
    {
        $parent = $this->context['parent'] ?? null;

        return is_array($parent) && $parent !== [] ? $parent : null;
    }
}
