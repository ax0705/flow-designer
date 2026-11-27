<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

use FlowDesigner\Support\Notification;

/**
 * Sends messages from "notification" steps and reminders about overdue tasks (email, in-app bell, Telegram, Slack…).
 * Texts come in every configured locale: send each person the text in their language.
 */
interface Notifier
{
    /** Return false if nothing was sent (the step records "skipped"). */
    public function send(Notification $notification): bool;
}
