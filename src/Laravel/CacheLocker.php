<?php

declare(strict_types=1);

namespace FlowDesigner\Laravel;

use FlowDesigner\Contracts\Locker;
use Illuminate\Contracts\Cache\Repository;

/**
 * Laravel atomic cache locks (database, redis, memcached, file…). With a shared cache store it works across several servers.
 * Re-entrant inside one request: a nested run() with the same key does not wait for itself.
 */
final class CacheLocker implements Locker
{
    /** @var array<string, int> */
    private array $held = [];

    public function __construct(private readonly Repository $cache, private readonly int $seconds = 120, private readonly int $waitSeconds = 15)
    {
    }

    public function run(string $key, callable $callback): void
    {
        if (isset($this->held[$key])) {
            $this->held[$key]++;
            try {
                $callback();
            } finally {
                $this->held[$key]--;
            }

            return;
        }
        /** @var \Illuminate\Contracts\Cache\LockProvider $store */
        $store = $this->cache->getStore();
        $lock = $store->lock('flow-designer:' . sha1($key), $this->seconds);
        $lock->block($this->waitSeconds);
        $this->held[$key] = 1;
        try {
            $callback();
        } finally {
            unset($this->held[$key]);
            $lock->release();
        }
    }
}
