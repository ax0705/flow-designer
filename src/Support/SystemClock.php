<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Contracts\Clock;

/** The real time, UTC. */
final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
