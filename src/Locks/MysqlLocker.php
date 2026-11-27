<?php

declare(strict_types=1);

namespace FlowDesigner\Locks;

use FlowDesigner\Contracts\Locker;
use PDO;

/** MySQL / MariaDB named locks (GET_LOCK): works across several web servers that share one database. */
final class MysqlLocker implements Locker
{
    /** @var array<string, int> */
    private array $held = [];

    public function __construct(private readonly PDO $pdo, private readonly int $waitSeconds = 15)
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
        $name = 'fd:' . substr(sha1($key), 0, 56);
        $statement = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute([$name, $this->waitSeconds]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new \RuntimeException('Timed out waiting for the lock ' . $key);
        }
        $this->held[$key] = 1;
        try {
            $callback();
        } finally {
            unset($this->held[$key]);
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }
}
