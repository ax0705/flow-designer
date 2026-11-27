<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

/**
 * One process is changed by one worker at a time: a task decision, an event and a timer may arrive at once
 * (from different web servers or cron). Locks/: NullLocker (one process only — tests), FileLocker (one server),
 * MysqlLocker (several servers, MySQL/MariaDB), Laravel\CacheLocker (Laravel cache locks).
 */
interface Locker
{
    /**
     * Run $callback while holding the lock $key. Must wait for the lock (a few seconds) rather than skip.
     * Locks of different keys may be nested.
     */
    public function run(string $key, callable $callback): void;
}
