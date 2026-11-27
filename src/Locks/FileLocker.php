<?php

declare(strict_types=1);

namespace FlowDesigner\Locks;

use FlowDesigner\Contracts\Locker;

/** Locks with flock() in a directory: fine for one server (web + cron on the same machine). */
final class FileLocker implements Locker
{
    /** @var array<string, int> */
    private array $held = [];

    public function __construct(private readonly string $directory, private readonly int $waitSeconds = 15)
    {
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the lock directory: ' . $directory);
        }
    }

    public function run(string $key, callable $callback): void
    {
        // Re-entrant within one PHP process (the engine may take the same lock again while holding it).
        if (isset($this->held[$key])) {
            $this->held[$key]++;
            try {
                $callback();
            } finally {
                $this->held[$key]--;
            }

            return;
        }
        $file = rtrim($this->directory, '/') . '/' . sha1($key) . '.lock';
        $handle = fopen($file, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open the lock file: ' . $file);
        }
        $deadline = microtime(true) + $this->waitSeconds;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);
                throw new \RuntimeException('Timed out waiting for the lock ' . $key);
            }
            usleep(50000);
        }
        $this->held[$key] = 1;
        try {
            $callback();
        } finally {
            unset($this->held[$key]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
