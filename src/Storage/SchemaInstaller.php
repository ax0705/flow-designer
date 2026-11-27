<?php

declare(strict_types=1);

namespace FlowDesigner\Storage;

use PDO;

/**
 * Creates the tables of PdoStore and PdoTaskGateway (MySQL / MariaDB, PostgreSQL, SQLite).
 *
 *   (new SchemaInstaller($pdo, 'flow_'))->install();     // safe to run again: CREATE TABLE IF NOT EXISTS
 *   echo implode(";\n", SchemaInstaller::statements('mysql', 'flow_'));   // or take the SQL and run it yourself
 *
 * Tables: {prefix}definitions, {prefix}instances, {prefix}steps, {prefix}log, {prefix}inbox, {prefix}tasks.
 * MySQL tables are InnoDB, utf8mb4, every table has a primary key (ready for replication).
 */
final class SchemaInstaller
{
    public const TABLES = ['definitions', 'instances', 'steps', 'log', 'inbox', 'tasks'];

    public function __construct(private readonly PDO $pdo, private readonly string $prefix = 'flow_')
    {
    }

    public function install(): void
    {
        foreach (self::statements($this->driver(), $this->prefix) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    public function uninstall(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            $this->pdo->exec('DROP TABLE IF EXISTS ' . $this->prefix . $table);
        }
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** @return list<string> */
    public static function statements(string $driver, string $prefix = 'flow_'): array
    {
        if (!preg_match('/^[a-z0-9_]{0,40}$/i', $prefix)) {
            throw new \InvalidArgumentException('Table prefix: letters, digits, underscore.');
        }
        $driver = in_array($driver, ['mysql', 'pgsql', 'sqlite'], true) ? $driver : 'mysql';
        $id = match ($driver) {
            'mysql' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'BIGSERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };
        $dt = match ($driver) {
            'mysql' => 'DATETIME',
            'pgsql' => 'TIMESTAMP(0)',
            default => 'TEXT',
        };
        $big = $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
        $tail = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $p = $prefix;

        $tables = [
            'definitions' => [
                "id $id",
                'tenant VARCHAR(64) NULL',
                'process_key VARCHAR(64) NOT NULL',
                'version INT NOT NULL DEFAULT 1',
                "status VARCHAR(16) NOT NULL DEFAULT 'published'",
                'enabled SMALLINT NOT NULL DEFAULT 1',
                'revision INT NOT NULL DEFAULT 0',
                'name_json TEXT NULL',
                'description_json TEXT NULL',
                'trigger_json TEXT NULL',
                "graph_json $big NOT NULL",
                'meta_json TEXT NULL',
                'updated_by VARCHAR(64) NULL',
                'updated_name VARCHAR(160) NULL',
                "created_at $dt NULL",
                "updated_at $dt NULL",
            ],
            'instances' => [
                'id VARCHAR(64) NOT NULL PRIMARY KEY',
                'tenant VARCHAR(64) NOT NULL',
                'definition_id VARCHAR(64) NOT NULL',
                'process_key VARCHAR(64) NOT NULL',
                'version INT NOT NULL',
                "status VARCHAR(16) NOT NULL DEFAULT 'running'",
                'result VARCHAR(32) NULL',
                'subject_type VARCHAR(32) NOT NULL',
                'subject_ref VARCHAR(64) NOT NULL',
                'subject_label VARCHAR(250) NULL',
                'subject_user VARCHAR(64) NULL',
                "context_json $big NULL",
                'started_by VARCHAR(64) NULL',
                'started_name VARCHAR(160) NULL',
                "started_at $dt NULL",
                "finished_at $dt NULL",
                "paused_at $dt NULL",
                'paused_by VARCHAR(64) NULL',
                'paused_name VARCHAR(160) NULL',
            ],
            'steps' => [
                "id $id",
                'instance_id VARCHAR(64) NOT NULL',
                'node VARCHAR(64) NOT NULL',
                'type VARCHAR(16) NOT NULL',
                "status VARCHAR(16) NOT NULL DEFAULT 'active'",
                'outcome VARCHAR(32) NULL',
                'tasks_json TEXT NULL',
                'data_json TEXT NULL',
                "wake_at $dt NULL",
                "escalate_at $dt NULL",
                "escalated_at $dt NULL",
                "started_at $dt NULL",
                "finished_at $dt NULL",
            ],
            'log' => [
                "id $id",
                'instance_id VARCHAR(64) NOT NULL',
                'node VARCHAR(64) NULL',
                'type VARCHAR(32) NOT NULL',
                'data_json TEXT NULL',
                'user_id VARCHAR(64) NULL',
                'user_name VARCHAR(160) NULL',
                "created_at $dt NULL",
            ],
            'inbox' => [
                'event_id VARCHAR(64) NOT NULL PRIMARY KEY',
                'tenant VARCHAR(64) NOT NULL',
                'event VARCHAR(80) NOT NULL',
                "created_at $dt NULL",
            ],
            'tasks' => [
                "id $id",
                'tenant VARCHAR(64) NOT NULL',
                'task_key VARCHAR(190) NOT NULL',
                'assignee VARCHAR(64) NULL',
                'queue VARCHAR(64) NULL',
                "kind VARCHAR(16) NOT NULL DEFAULT 'task'",
                'title VARCHAR(255) NOT NULL',
                'description TEXT NULL',
                'texts_json TEXT NULL',
                'priority SMALLINT NOT NULL DEFAULT 2',
                "due_at $dt NULL",
                'url VARCHAR(500) NULL',
                'checklist_json TEXT NULL',
                'instance_id VARCHAR(64) NULL',
                'process_name VARCHAR(255) NULL',
                'node VARCHAR(64) NULL',
                'subject_label VARCHAR(250) NULL',
                "status VARCHAR(16) NOT NULL DEFAULT 'open'",
                'outcome VARCHAR(32) NULL',
                'note TEXT NULL',
                'finished_by VARCHAR(64) NULL',
                "created_at $dt NULL",
                "finished_at $dt NULL",
            ],
        ];
        $indexes = [
            'definitions' => [['tenant', 'process_key', 'status']],
            'instances' => [['tenant', 'process_key', 'subject_ref', 'status'], ['tenant', 'subject_type', 'subject_ref'], ['tenant', 'status']],
            'steps' => [['instance_id'], ['status', 'wake_at'], ['status', 'escalate_at']],
            'log' => [['instance_id']],
            'inbox' => [['created_at']],
            'tasks' => [['tenant', 'assignee', 'status'], ['tenant', 'queue', 'status']],
        ];
        $unique = ['tasks' => ['task_key']];

        $out = [];
        foreach ($tables as $table => $columns) {
            $lines = $columns;
            if ($driver === 'mysql') {
                foreach ($indexes[$table] ?? [] as $cols) {
                    $lines[] = 'KEY ' . $p . $table . '_' . implode('_', $cols) . '_idx (' . implode(', ', $cols) . ')';
                }
                foreach ($unique[$table] ?? [] as $col) {
                    $lines[] = 'UNIQUE KEY ' . $p . $table . '_' . $col . '_uq (' . $col . ')';
                }
            }
            $out[] = 'CREATE TABLE IF NOT EXISTS ' . $p . $table . " (\n    " . implode(",\n    ", $lines) . "\n)" . $tail;
            if ($driver !== 'mysql') {
                foreach ($indexes[$table] ?? [] as $cols) {
                    $out[] = 'CREATE INDEX IF NOT EXISTS ' . $p . $table . '_' . implode('_', $cols) . '_idx ON ' . $p . $table . ' (' . implode(', ', $cols) . ')';
                }
                foreach ($unique[$table] ?? [] as $col) {
                    $out[] = 'CREATE UNIQUE INDEX IF NOT EXISTS ' . $p . $table . '_' . $col . '_uq ON ' . $p . $table . ' (' . $col . ')';
                }
            }
        }

        return $out;
    }
}
