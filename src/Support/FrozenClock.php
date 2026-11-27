<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Contracts\Clock;

/** A clock you move by hand — for tests: $clock->travel('+6 minutes'); $engine->tick(); */
final class FrozenClock implements Clock
{
    private \DateTimeImmutable $now;

    public function __construct(?\DateTimeImmutable $now = null)
    {
        $this->now = ($now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function travel(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }

    public function set(\DateTimeImmutable $now): void
    {
        $this->now = $now->setTimezone(new \DateTimeZone('UTC'));
    }
}
