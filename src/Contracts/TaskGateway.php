<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

use FlowDesigner\Support\TaskRequest;

/**
 * Where "task" and "approval" steps put work for people: your task list, CRM activities, tickets…
 * The library ships PdoTaskGateway (a simple task table) if you have none.
 *
 * When a person finishes a task, call Engine::taskFinished() with the task key — the process moves on.
 */
interface TaskGateway
{
    /**
     * Create a task. Creating the same key twice must not create a second task.
     * Return false if the task could not be created (the step then fails with "no_assignee").
     */
    public function open(TaskRequest $task): bool;

    /**
     * The engine closes a task itself (another assignee did it, an event closed the step, the process ended).
     * Do NOT call Engine::taskFinished() for closes made by the engine.
     *
     * @param string $status done | cancelled
     */
    public function close(string $tenant, string $key, string $status, ?string $note = null): void;
}
