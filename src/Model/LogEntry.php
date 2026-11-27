<?php

declare(strict_types=1);

namespace FlowDesigner\Model;

/**
 * A line of the process history. Types: started, step, task_created, task_finished, event, escalated, timer, timeout,
 * completed, cancelled, failed, paused, resumed, deferred, subprocess_started, subprocess_finished,
 * action_done, action_retry, action_failed, action_retry_now. Texts for them are in the "log" section of the translations.
 */
final class LogEntry
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public string $instanceId,
        public ?string $node,
        public string $type,
        public array $data = [],
        public ?string $userId = null,
        public ?string $userName = null,
        public ?\DateTimeImmutable $createdAt = null,
        public ?string $id = null,
    ) {
    }
}
