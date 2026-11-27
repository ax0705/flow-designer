<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

/** The current time (UTC). Replace it in tests to move time forward. */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
