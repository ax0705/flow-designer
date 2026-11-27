<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Contracts\Notifier;

/** Default notifier: nothing is sent. */
final class NullNotifier implements Notifier
{
    public function send(Notification $notification): bool
    {
        return false;
    }
}
