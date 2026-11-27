<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

/**
 * Result of resolving a "who" field: either concrete users (each gets an own copy of the task; the first who finishes
 * closes the others) or a queue — one task for a group/position that anyone in it can take.
 */
final class Assignment
{
    /** @param list<string> $users */
    public function __construct(
        public readonly array $users = [],
        public readonly ?string $queue = null,
    ) {
    }

    /** @param list<int|string> $users */
    public static function users(array $users): self
    {
        return new self(array_values(array_unique(array_map('strval', array_filter($users, static fn ($u) => $u !== null && $u !== '' && $u !== 0)))));
    }

    public static function queue(string $queue): self
    {
        return new self([], $queue);
    }

    public static function nobody(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->users === [] && ($this->queue === null || $this->queue === '');
    }
}
