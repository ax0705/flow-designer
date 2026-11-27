<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Contracts\TaskGateway;

/** Default task gateway: tasks are not created (task steps fail with "no_assignee"). Use PdoTaskGateway or your own. */
final class NullTaskGateway implements TaskGateway
{
    public function open(TaskRequest $task): bool
    {
        return false;
    }

    public function close(string $tenant, string $key, string $status, ?string $note = null): void
    {
    }
}
