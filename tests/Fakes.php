<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use FlowDesigner\Actions\Action;
use FlowDesigner\Actions\ActionContext;
use FlowDesigner\Actions\ActionResult;
use FlowDesigner\Contracts\Directory;
use FlowDesigner\Contracts\Notifier;
use FlowDesigner\Contracts\TaskGateway;
use FlowDesigner\Model\Instance;
use FlowDesigner\Support\Assignment;
use FlowDesigner\Support\Notification;
use FlowDesigner\Support\TaskRequest;

final class RecordingTasks implements TaskGateway
{
    /** @var array<string, TaskRequest> */
    public array $open = [];

    /** @var array<string, string> key => status */
    public array $closed = [];

    public function open(TaskRequest $task): bool
    {
        $this->open[$task->key] ??= $task;

        return true;
    }

    public function close(string $tenant, string $key, string $status, ?string $note = null): void
    {
        unset($this->open[$key]);
        $this->closed[$key] = $status;
    }

    /** @return list<TaskRequest> */
    public function for(string $user): array
    {
        return array_values(array_filter($this->open, static fn (TaskRequest $t) => $t->assignee === $user));
    }
}

final class RecordingNotifier implements Notifier
{
    /** @var list<Notification> */
    public array $sent = [];

    public function send(Notification $notification): bool
    {
        $this->sent[] = $notification;

        return true;
    }
}

final class RoleDirectory implements Directory
{
    /** @param array<string, list<string>> $roles */
    public function __construct(private readonly array $roles = [])
    {
    }

    public function resolve(string $tenant, array $selectors, Instance $instance, int $limit): Assignment
    {
        if (isset($selectors['team'])) {
            return Assignment::queue('team:' . $selectors['team']);
        }

        return Assignment::users($this->roles[(string) ($selectors['role'] ?? '')] ?? []);
    }
}

final class PingAction implements Action
{
    /** @var list<ActionResult> */
    public array $script = [];

    /** @var list<string> */
    public array $keys = [];

    public function key(): string
    {
        return 'test.ping';
    }

    public function describe(string $locale): array
    {
        return ['title' => 'Ping', 'description' => 'Test action', 'outcomes' => ['pong' => 'pong received']];
    }

    public function params(string $tenant, string $locale): array
    {
        return [['name' => 'target', 'type' => 'text', 'label' => 'Target', 'required' => true]];
    }

    public function run(ActionContext $context): ActionResult
    {
        $this->keys[] = $context->key();

        return array_shift($this->script) ?? ActionResult::done('pong');
    }
}
