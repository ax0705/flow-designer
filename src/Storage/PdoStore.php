<?php

declare(strict_types=1);

namespace FlowDesigner\Storage;

use FlowDesigner\Contracts\DefinitionStore;
use FlowDesigner\Contracts\Store;
use FlowDesigner\Model\Definition;
use FlowDesigner\Model\Instance;
use FlowDesigner\Model\LogEntry;
use FlowDesigner\Model\Step;
use PDO;

/**
 * Keeps processes in SQL tables through PDO (MySQL / MariaDB, PostgreSQL, SQLite).
 *
 *   $pdo = new PDO('mysql:host=127.0.0.1;dbname=app;charset=utf8mb4', $user, $password);
 *   $store = new PdoStore($pdo, 'flow_');
 *   (new SchemaInstaller($pdo, 'flow_'))->install();   // once
 *
 * A definition with tenant = NULL is shared: every tenant uses it unless it has its own definition with the same key.
 */
final class PdoStore implements Store, DefinitionStore
{
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly PDO $pdo, private readonly string $prefix = 'flow_')
    {
        if (!preg_match('/^[a-z0-9_]{0,40}$/i', $prefix)) {
            throw new \InvalidArgumentException('Table prefix: letters, digits, underscore.');
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    // ================================================================ definitions

    /** Save a published definition directly (code-defined processes, imports). */
    public function addDefinition(Definition $definition): Definition
    {
        $definition = clone $definition;
        $definition->status = Definition::PUBLISHED;
        $this->insertDefinition($definition);

        return $definition;
    }

    public function findDefinition(string $tenant, string $key): ?Definition
    {
        $own = $this->one('SELECT * FROM ' . $this->table('definitions') . " WHERE process_key = ? AND status = 'published' AND tenant = ? ORDER BY version DESC", [$key, $tenant]);
        if ($own !== null) {
            return (int) $own['enabled'] === 1 ? $this->definition($own) : null;
        }
        $shared = $this->one('SELECT * FROM ' . $this->table('definitions') . " WHERE process_key = ? AND status = 'published' AND tenant IS NULL AND enabled = 1 ORDER BY version DESC", [$key]);

        return $shared === null ? null : $this->definition($shared);
    }

    public function definitionById(string $id): ?Definition
    {
        $row = $this->one('SELECT * FROM ' . $this->table('definitions') . ' WHERE id = ?', [$id]);

        return $row === null ? null : $this->definition($row);
    }

    public function definitionsTriggeredBy(string $tenant, string $event): iterable
    {
        $keys = $this->column('SELECT DISTINCT process_key FROM ' . $this->table('definitions') . " WHERE status = 'published' AND (tenant = ? OR tenant IS NULL)", [$tenant]);
        $out = [];
        foreach ($keys as $key) {
            $definition = $this->findDefinition($tenant, (string) $key);
            if ($definition !== null && $definition->triggerEvent() === $event) {
                $out[] = $definition;
            }
        }

        return $out;
    }

    public function draft(string $tenant, string $key): ?Definition
    {
        $row = $this->one('SELECT * FROM ' . $this->table('definitions') . " WHERE tenant = ? AND process_key = ? AND status = 'draft'", [$tenant, $key]);

        return $row === null ? null : $this->definition($row);
    }

    public function saveDraft(Definition $draft): void
    {
        $draft->status = Definition::DRAFT;
        if ($draft->id === null) {
            $this->insertDefinition($draft);

            return;
        }
        $this->exec('UPDATE ' . $this->table('definitions') . ' SET name_json = ?, description_json = ?, trigger_json = ?, graph_json = ?, meta_json = ?, revision = ?,'
            . ' updated_by = ?, updated_name = ?, updated_at = ? WHERE id = ?', [
                $this->json($draft->name), $this->json($draft->description), $this->json($draft->trigger), $this->json($draft->graph), $this->json($draft->meta),
                $draft->revision, $draft->updatedBy, $draft->updatedName, $this->now(), $draft->id,
            ]);
    }

    public function deleteDraft(string $tenant, string $key): void
    {
        $this->exec('DELETE FROM ' . $this->table('definitions') . " WHERE tenant = ? AND process_key = ? AND status = 'draft'", [$tenant, $key]);
    }

    public function latestPublished(string $tenant, string $key): ?Definition
    {
        $row = $this->one('SELECT * FROM ' . $this->table('definitions') . " WHERE tenant = ? AND process_key = ? AND status = 'published' ORDER BY version DESC", [$tenant, $key]);

        return $row === null ? null : $this->definition($row);
    }

    public function publish(Definition $definition): Definition
    {
        $this->pdo->beginTransaction();
        try {
            $tenantSql = $definition->tenant === null ? 'tenant IS NULL' : 'tenant = ?';
            $args = $definition->tenant === null ? [$definition->key] : [$definition->key, $definition->tenant];
            $version = (int) $this->value('SELECT MAX(version) FROM ' . $this->table('definitions') . " WHERE process_key = ? AND $tenantSql AND status <> 'draft'", $args);
            $enabled = $this->value('SELECT enabled FROM ' . $this->table('definitions') . " WHERE process_key = ? AND $tenantSql AND status = 'published' ORDER BY version DESC", $args);
            $this->exec('UPDATE ' . $this->table('definitions') . " SET status = 'archived', updated_at = ? WHERE process_key = ? AND $tenantSql AND status = 'published'", [$this->now(), ...$args]);
            $this->exec('DELETE FROM ' . $this->table('definitions') . " WHERE process_key = ? AND $tenantSql AND status = 'draft'", $args);
            $new = clone $definition;
            $new->id = null;
            $new->version = $version + 1;
            $new->status = Definition::PUBLISHED;
            $new->enabled = $enabled === null ? $definition->enabled : (int) $enabled === 1;
            $this->insertDefinition($new);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $new;
    }

    public function definitions(string $tenant): array
    {
        $rows = $this->rows('SELECT * FROM ' . $this->table('definitions') . " WHERE tenant = ? AND status IN ('published', 'draft') ORDER BY process_key, version DESC", [$tenant]);
        $out = [];
        foreach ($rows as $row) {
            $key = (string) $row['process_key'];
            if ($row['status'] === 'published') {
                if (!isset($out[$key]) || $out[$key]->status === Definition::DRAFT) {
                    $out[$key] = $this->definition($row);
                }
            } elseif (!isset($out[$key])) {
                $out[$key] = $this->definition($row);
            }
        }

        return array_values($out);
    }

    public function setEnabled(string $tenant, string $key, bool $enabled): void
    {
        $this->exec('UPDATE ' . $this->table('definitions') . ' SET enabled = ? WHERE tenant = ? AND process_key = ?', [$enabled ? 1 : 0, $tenant, $key]);
    }

    public function deleteDefinition(string $tenant, string $key): void
    {
        // Running processes need their version: archive published ones, drop drafts.
        $this->exec('DELETE FROM ' . $this->table('definitions') . " WHERE tenant = ? AND process_key = ? AND status = 'draft'", [$tenant, $key]);
        $this->exec('UPDATE ' . $this->table('definitions') . " SET status = 'archived', enabled = 0 WHERE tenant = ? AND process_key = ?", [$tenant, $key]);
    }

    private function insertDefinition(Definition $d): void
    {
        $now = $this->now();
        $this->exec('INSERT INTO ' . $this->table('definitions') . ' (tenant, process_key, version, status, enabled, revision, name_json, description_json, trigger_json,'
            . ' graph_json, meta_json, updated_by, updated_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $d->tenant, $d->key, $d->version, $d->status, $d->enabled ? 1 : 0, $d->revision, $this->json($d->name), $this->json($d->description),
                $this->json($d->trigger), $this->json($d->graph), $this->json($d->meta), $d->updatedBy, $d->updatedName, $now, $now,
            ]);
        $d->id = (string) $this->lastId('definitions');
    }

    /** @param array<string, mixed> $r */
    private function definition(array $r): Definition
    {
        return new Definition(
            id: (string) $r['id'], tenant: $r['tenant'] === null ? null : (string) $r['tenant'], key: (string) $r['process_key'], version: (int) $r['version'],
            name: $this->decode($r['name_json'], ''), description: $this->decode($r['description_json'], null),
            trigger: (array) $this->decode($r['trigger_json'], ['event' => 'manual', 'once_per_subject' => false]),
            graph: (array) $this->decode($r['graph_json'], ['nodes' => [], 'edges' => []]), status: (string) $r['status'],
            revision: (int) $r['revision'], enabled: (int) $r['enabled'] === 1, meta: (array) $this->decode($r['meta_json'], []),
            updatedBy: $r['updated_by'] === null ? null : (string) $r['updated_by'], updatedName: $r['updated_name'] === null ? null : (string) $r['updated_name'],
            updatedAt: $this->date($r['updated_at']),
        );
    }

    // ================================================================ instances

    public function insertInstance(Instance $i): void
    {
        $this->exec('INSERT INTO ' . $this->table('instances') . ' (id, tenant, definition_id, process_key, version, status, result, subject_type, subject_ref, subject_label,'
            . ' subject_user, context_json, started_by, started_name, started_at, finished_at, paused_at, paused_by, paused_name)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $i->id, $i->tenant, $i->definitionId, $i->key, $i->version, $i->status, $i->result, $i->subjectType, $i->subjectRef, $i->subjectLabel,
                $i->subjectUser, $this->json($i->context), $i->startedBy, $i->startedName, $this->fmt($i->startedAt), $this->fmt($i->finishedAt),
                $this->fmt($i->pausedAt), $i->pausedBy, $i->pausedName,
            ]);
    }

    public function updateInstance(Instance $i): void
    {
        $this->exec('UPDATE ' . $this->table('instances') . ' SET status = ?, result = ?, subject_label = ?, context_json = ?, finished_at = ?, paused_at = ?,'
            . ' paused_by = ?, paused_name = ? WHERE id = ?', [
                $i->status, $i->result, $i->subjectLabel, $this->json($i->context), $this->fmt($i->finishedAt), $this->fmt($i->pausedAt), $i->pausedBy, $i->pausedName, $i->id,
            ]);
    }

    public function findInstance(string $id): ?Instance
    {
        $row = $this->one('SELECT * FROM ' . $this->table('instances') . ' WHERE id = ?', [$id]);

        return $row === null ? null : $this->instance($row);
    }

    public function hasRunningInstance(string $tenant, string $key, string $subjectRef): bool
    {
        return $this->value('SELECT 1 FROM ' . $this->table('instances') . " WHERE tenant = ? AND process_key = ? AND subject_ref = ? AND status = 'running'", [$tenant, $key, $subjectRef]) !== null;
    }

    /**
     * Instances of a tenant for your lists.
     *
     * @param array{status?: string, key?: string, subject_ref?: string} $filter
     * @return list<Instance>
     */
    public function instances(string $tenant, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $where = ['tenant = ?'];
        $args = [$tenant];
        foreach (['status' => 'status', 'key' => 'process_key', 'subject_ref' => 'subject_ref'] as $name => $column) {
            if (isset($filter[$name]) && $filter[$name] !== '') {
                $where[] = $column . ' = ?';
                $args[] = (string) $filter[$name];
            }
        }
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);

        return array_map(fn (array $r) => $this->instance($r), $this->rows('SELECT * FROM ' . $this->table('instances') . ' WHERE ' . implode(' AND ', $where)
            . " ORDER BY started_at DESC LIMIT $limit OFFSET $offset", $args));
    }

    /** @param array<string, mixed> $r */
    private function instance(array $r): Instance
    {
        return new Instance(
            id: (string) $r['id'], tenant: (string) $r['tenant'], definitionId: (string) $r['definition_id'], key: (string) $r['process_key'], version: (int) $r['version'],
            subjectType: (string) $r['subject_type'], subjectRef: (string) $r['subject_ref'],
            subjectLabel: $r['subject_label'] === null ? null : (string) $r['subject_label'], subjectUser: $r['subject_user'] === null ? null : (string) $r['subject_user'],
            status: (string) $r['status'], result: $r['result'] === null ? null : (string) $r['result'], context: (array) $this->decode($r['context_json'], []),
            startedBy: $r['started_by'] === null ? null : (string) $r['started_by'], startedName: $r['started_name'] === null ? null : (string) $r['started_name'],
            startedAt: $this->date($r['started_at']), finishedAt: $this->date($r['finished_at']), pausedAt: $this->date($r['paused_at']),
            pausedBy: $r['paused_by'] === null ? null : (string) $r['paused_by'], pausedName: $r['paused_name'] === null ? null : (string) $r['paused_name'],
        );
    }

    // ================================================================ steps

    public function insertStep(Step $s): void
    {
        $this->exec('INSERT INTO ' . $this->table('steps') . ' (instance_id, node, type, status, outcome, tasks_json, data_json, wake_at, escalate_at, escalated_at,'
            . ' started_at, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $s->instanceId, $s->node, $s->type, $s->status, $s->outcome, $this->json($s->tasks), $this->json($s->data), $this->fmt($s->wakeAt),
                $this->fmt($s->escalateAt), $this->fmt($s->escalatedAt), $this->fmt($s->startedAt), $this->fmt($s->finishedAt),
            ]);
        $s->id = (string) $this->lastId('steps');
    }

    public function updateStep(Step $s): void
    {
        $this->exec('UPDATE ' . $this->table('steps') . ' SET status = ?, outcome = ?, tasks_json = ?, data_json = ?, wake_at = ?, escalate_at = ?, escalated_at = ?,'
            . ' finished_at = ? WHERE id = ?', [
                $s->status, $s->outcome, $this->json($s->tasks), $this->json($s->data), $this->fmt($s->wakeAt), $this->fmt($s->escalateAt),
                $this->fmt($s->escalatedAt), $this->fmt($s->finishedAt), $s->id,
            ]);
    }

    public function steps(string $instanceId): array
    {
        return array_map(fn (array $r) => $this->step($r), $this->rows('SELECT * FROM ' . $this->table('steps') . ' WHERE instance_id = ? ORDER BY id', [$instanceId]));
    }

    public function findStep(string $instanceId, string $stepId): ?Step
    {
        if (!ctype_digit($stepId)) {
            return null;
        }
        $row = $this->one('SELECT * FROM ' . $this->table('steps') . ' WHERE id = ? AND instance_id = ?', [(int) $stepId, $instanceId]);

        return $row === null ? null : $this->step($row);
    }

    public function waitingSteps(string $tenant, string $subjectType, string $subjectRef): array
    {
        return array_map(fn (array $r) => $this->step($r), $this->rows('SELECT s.* FROM ' . $this->table('steps') . ' s JOIN ' . $this->table('instances')
            . " i ON i.id = s.instance_id WHERE s.status = 'active' AND s.type IN ('task', 'wait') AND i.tenant = ? AND i.status = 'running'"
            . ' AND i.subject_type = ? AND i.subject_ref = ? ORDER BY s.id', [$tenant, $subjectType, $subjectRef]));
    }

    public function dueSteps(\DateTimeImmutable $now, int $limit): array
    {
        $limit = max(1, min(5000, $limit));

        return array_map(fn (array $r) => $this->step($r), $this->rows('SELECT s.* FROM ' . $this->table('steps') . ' s JOIN ' . $this->table('instances')
            . " i ON i.id = s.instance_id WHERE s.status = 'active' AND s.type IN ('timer', 'wait', 'action') AND s.wake_at IS NOT NULL AND s.wake_at <= ?"
            . " AND i.status = 'running' AND i.paused_at IS NULL ORDER BY s.wake_at LIMIT $limit", [$this->fmt($now)]));
    }

    public function dueEscalations(\DateTimeImmutable $now, int $limit): array
    {
        $limit = max(1, min(5000, $limit));

        return array_map(fn (array $r) => $this->step($r), $this->rows('SELECT s.* FROM ' . $this->table('steps') . ' s JOIN ' . $this->table('instances')
            . " i ON i.id = s.instance_id WHERE s.status = 'active' AND s.type = 'task' AND s.escalated_at IS NULL AND s.escalate_at IS NOT NULL AND s.escalate_at <= ?"
            . " AND i.status = 'running' AND i.paused_at IS NULL ORDER BY s.escalate_at LIMIT $limit", [$this->fmt($now)]));
    }

    /** @param array<string, mixed> $r */
    private function step(array $r): Step
    {
        return new Step(
            id: (string) $r['id'], instanceId: (string) $r['instance_id'], node: (string) $r['node'], type: (string) $r['type'], status: (string) $r['status'],
            outcome: $r['outcome'] === null ? null : (string) $r['outcome'], tasks: array_values((array) $this->decode($r['tasks_json'], [])),
            data: (array) $this->decode($r['data_json'], []), wakeAt: $this->date($r['wake_at']), escalateAt: $this->date($r['escalate_at']),
            escalatedAt: $this->date($r['escalated_at']), startedAt: $this->date($r['started_at']), finishedAt: $this->date($r['finished_at']),
        );
    }

    // ================================================================ history, events

    public function addLog(LogEntry $e): void
    {
        $this->exec('INSERT INTO ' . $this->table('log') . ' (instance_id, node, type, data_json, user_id, user_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [
            $e->instanceId, $e->node, $e->type, $e->data === [] ? null : $this->json($e->data), $e->userId, $e->userName, $this->fmt($e->createdAt ?? new \DateTimeImmutable()),
        ]);
    }

    public function log(string $instanceId): array
    {
        return array_map(fn (array $r) => new LogEntry((string) $r['instance_id'], $r['node'] === null ? null : (string) $r['node'], (string) $r['type'],
            (array) $this->decode($r['data_json'], []), $r['user_id'] === null ? null : (string) $r['user_id'], $r['user_name'] === null ? null : (string) $r['user_name'],
            $this->date($r['created_at']), (string) $r['id']), $this->rows('SELECT * FROM ' . $this->table('log') . ' WHERE instance_id = ? ORDER BY id', [$instanceId]));
    }

    public function eventSeen(string $eventId): bool
    {
        return $this->value('SELECT 1 FROM ' . $this->table('inbox') . ' WHERE event_id = ?', [mb_substr($eventId, 0, 64)]) !== null;
    }

    public function rememberEvent(string $eventId, string $tenant, string $event): void
    {
        try {
            $this->exec('INSERT INTO ' . $this->table('inbox') . ' (event_id, tenant, event, created_at) VALUES (?, ?, ?, ?)', [mb_substr($eventId, 0, 64), $tenant, $event, $this->now()]);
        } catch (\PDOException) {
            // already remembered
        }
    }

    /** Delete remembered event ids older than $days (run daily). */
    public function pruneInbox(int $days = 30): int
    {
        $before = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-' . max(1, $days) . ' days');

        return $this->exec('DELETE FROM ' . $this->table('inbox') . ' WHERE created_at < ?', [$this->fmt($before)]);
    }

    // ================================================================ SQL helpers

    /** @param list<mixed> $args */
    private function exec(string $sql, array $args = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($args);

        return $statement->rowCount();
    }

    /** @param list<mixed> $args @return list<array<string, mixed>> */
    private function rows(string $sql, array $args = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($args);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $args @return array<string, mixed>|null */
    private function one(string $sql, array $args = []): ?array
    {
        $statement = $this->pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($args);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param list<mixed> $args */
    private function value(string $sql, array $args = []): mixed
    {
        $row = $this->one($sql, $args);

        return $row === null ? null : reset($row);
    }

    /** @param list<mixed> $args @return list<mixed> */
    private function column(string $sql, array $args = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($args);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    private function lastId(string $table): string
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return (string) $this->pdo->lastInsertId($driver === 'pgsql' ? $this->table($table) . '_id_seq' : null);
    }

    private function json(mixed $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function decode(mixed $value, mixed $default): mixed
    {
        if (!is_string($value) || $value === '') {
            return $default;
        }
        $decoded = json_decode($value, true);

        return $decoded === null && $value !== 'null' ? $default : $decoded;
    }

    private function fmt(?\DateTimeInterface $date): ?string
    {
        return $date === null ? null : \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat(self::FORMAT, substr((string) $value, 0, 19), new \DateTimeZone('UTC'));

        return $date === false ? null : $date;
    }

    private function now(): string
    {
        return (string) $this->fmt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
