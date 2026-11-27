<?php

declare(strict_types=1);

namespace FlowDesigner\Actions;

/**
 * - done($outcome, $data): the action worked; the process follows the line with $outcome; $data is available as {last.*}.
 * - retry($error): a temporary failure (no connection…) — the engine retries after a pause.
 * - fail($error): it will not work (no such record…) — no retries: a task for people or the "failed" line.
 * An exception thrown by run() is treated as retry().
 */
final class ActionResult
{
    public const DONE = 'done';
    public const RETRY = 'retry';
    public const FAIL = 'fail';

    /** @param array<string, scalar|null> $data */
    private function __construct(
        public readonly string $status,
        public readonly string $outcome = 'done',
        public readonly array $data = [],
        public readonly ?string $error = null,
    ) {
    }

    /** @param array<string, scalar|null> $data */
    public static function done(string $outcome = 'done', array $data = []): self
    {
        return new self(self::DONE, $outcome, $data);
    }

    public static function retry(string $error): self
    {
        return new self(self::RETRY, 'failed', [], mb_substr($error, 0, 300));
    }

    public static function fail(string $error): self
    {
        return new self(self::FAIL, 'failed', [], mb_substr($error, 0, 300));
    }
}
