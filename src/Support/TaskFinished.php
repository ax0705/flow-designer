<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

/**
 * A person finished a task created by the engine. Pass it to Engine::taskFinished().
 *
 * outcome: done (task done), approved | returned | rejected (approval decision), cancelled.
 * Any other outcome is allowed too — a line "on" that outcome will be followed.
 */
final class TaskFinished
{
    public function __construct(
        public readonly string $tenant,
        public readonly string $key,
        public readonly string $outcome,
        public readonly ?string $actorId = null,
        public readonly ?string $actorName = null,
        public readonly ?string $note = null,
        public readonly ?string $taskId = null,
    ) {
    }
}
