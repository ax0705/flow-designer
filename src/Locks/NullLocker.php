<?php

declare(strict_types=1);

namespace FlowDesigner\Locks;

use FlowDesigner\Contracts\Locker;

/** No locking: only for tests or a single worker that never runs in parallel. */
final class NullLocker implements Locker
{
    public function run(string $key, callable $callback): void
    {
        $callback();
    }
}
