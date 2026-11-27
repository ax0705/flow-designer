<?php

declare(strict_types=1);

namespace FlowDesigner\Tasks;

use FlowDesigner\Contracts\TaskGateway;
use FlowDesigner\Support\TaskFinished;
use FlowDesigner\Support\TaskRequest;
use PDO;

/**
 * A ready task list in the {prefix}tasks table, for applications that have none.
 *
 *   $tasks = new PdoTaskGateway($pdo, 'flow_');
 *   $engine = new Engine($store, tasks: $tasks, …);
 *
 *   // the page "My tasks":
 *   foreach ($tasks->openFor($tenant, $userId, queues: ['sales']) as $task) { … }
 *
 *   // the person pressed "Done" / "Approve":
 *   $finished = $tasks->finish($tenant, $taskId, 'approved', $userId, $userName, $note);
 *   if ($finished !== null) { $engine->taskFinished($finished); }
 *
 * Each row: id, tenant, task_key, assignee, queue, kind, title, description, texts (titles/descriptions by locale), priority,
 * due_at, url, checklist, instance_id, process_name, node, subject_label, status (open|done|cancelled), outcome, note, finished_by.
 */
final class PdoTaskGateway implements TaskGateway
{
    public const OUTCOMES = [
        'task' => ['done', 'cancelled'],
        'approval' => ['approved', 'returned', 'rejected', 'cancelled'],
    ];

    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly PDO $pdo, private readonly string $prefix = 'flow_')
    {
        if (!preg_match('/^[a-z0-9_]{0,40}$/i', $prefix)) {
            throw new \InvalidArgumentException('Table prefix: letters, digits, underscore.');
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function open(TaskRequest $task): bool
    {
        if ($this->find($task->tenant, $task->key, byKey: true) !== null) {
            return true;
        }
        try {
            $this->pdo->prepare('INSERT INTO ' . $this->table() . ' (tenant, task_key, assignee, queue, kind, title, description, texts_json, priority, due_at, url,'
                . ' checklist_json, instance_id, process_name, node, subject_label, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $task->tenant, mb_substr($task->key, 0, 190), $task->assignee, $task->queue, $task->isApproval() ? 'approval' : 'task',
                    mb_substr($task->title !== '' ? $task->title : '—', 0, 255), $task->description,
                    json_encode(['titles' => $task->titles, 'descriptions' => $task->descriptions], JSON_UNESCAPED_UNICODE),
                    max(1, min(4, $task->priority)), $this->fmt($task->dueAt), $task->url, json_encode($task->checklist, JSON_UNESCAPED_UNICODE),
                    $task->instanceId, mb_substr($task->processName, 0, 255), $task->node, $task->subjectLabel !== null ? mb_substr($task->subjectLabel, 0, 250) : null,
                    'open', $this->fmt(new \DateTimeImmutable()),
                ]);
        } catch (\PDOException) {
            // the same key at the same moment — unique index
            return $this->find($task->tenant, $task->key, byKey: true) !== null;
        }

        return true;
    }

    public function close(string $tenant, string $key, string $status, ?string $note = null): void
    {
        $this->pdo->prepare('UPDATE ' . $this->table() . " SET status = ?, note = COALESCE(?, note), finished_at = ? WHERE tenant = ? AND task_key = ? AND status = 'open'")
            ->execute([$status === 'done' ? 'done' : 'cancelled', $note, $this->fmt(new \DateTimeImmutable()), $tenant, $key]);
    }

    /**
     * Open tasks of a person: their own and those of their queues (groups).
     *
     * @param list<string> $queues
     * @return list<array<string, mixed>>
     */
    public function openFor(string $tenant, string $userId, array $queues = [], int $limit = 100): array
    {
        $where = 'assignee = ?';
        $args = [$tenant, $userId];
        $queues = array_values(array_filter(array_map('strval', $queues), static fn ($q) => $q !== ''));
        if ($queues !== []) {
            $where = '(assignee = ? OR queue IN (' . implode(', ', array_fill(0, count($queues), '?')) . '))';
            $args = [...$args, ...$queues];
        }
        $limit = max(1, min(500, $limit));
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->table() . " WHERE tenant = ? AND status = 'open' AND $where"
            . " ORDER BY priority DESC, CASE WHEN due_at IS NULL THEN 1 ELSE 0 END, due_at, id LIMIT $limit");
        $statement->execute($args);

        return array_map(fn (array $r) => $this->row($r), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** All tasks of a process run (for its page). @return list<array<string, mixed>> */
    public function forInstance(string $tenant, string $instanceId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->table() . ' WHERE tenant = ? AND instance_id = ? ORDER BY id');
        $statement->execute([$tenant, $instanceId]);

        return array_map(fn (array $r) => $this->row($r), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed>|null */
    public function find(string $tenant, string $idOrKey, bool $byKey = false): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->table() . ' WHERE tenant = ? AND ' . ($byKey ? 'task_key' : 'id') . ' = ? LIMIT 1');
        $statement->execute([$tenant, $byKey ? $idOrKey : (ctype_digit($idOrKey) ? (int) $idOrKey : -1)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->row($row);
    }

    /**
     * A person finished an open task. Returns what to pass to Engine::taskFinished(), or null when the task is not open,
     * the outcome does not fit the task kind, or the person may not finish it (check permissions yourself first:
     * $mayActForQueue says whether the person belongs to the task's queue).
     */
    public function finish(string $tenant, string $taskId, string $outcome, string $userId, ?string $userName = null, ?string $note = null, bool $mayActForQueue = false): ?TaskFinished
    {
        $task = $this->find($tenant, $taskId);
        if ($task === null || $task['status'] !== 'open' || !in_array($outcome, self::OUTCOMES[$task['kind']] ?? self::OUTCOMES['task'], true)) {
            return null;
        }
        if ($task['assignee'] !== null ? $task['assignee'] !== $userId : !$mayActForQueue) {
            return null;
        }
        $statement = $this->pdo->prepare('UPDATE ' . $this->table() . " SET status = ?, outcome = ?, note = ?, finished_by = ?, finished_at = ? WHERE id = ? AND status = 'open'");
        $statement->execute([$outcome === 'cancelled' ? 'cancelled' : 'done', $outcome, $note !== null ? mb_substr($note, 0, 4000) : null, $userId,
            $this->fmt(new \DateTimeImmutable()), (int) $task['id']]);
        if ($statement->rowCount() !== 1) {
            return null; // someone else was faster
        }

        return new TaskFinished($tenant, (string) $task['task_key'], $outcome, $userId, $userName, $note, (string) $task['id']);
    }

    private function table(): string
    {
        return $this->prefix . 'tasks';
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function row(array $r): array
    {
        $texts = json_decode((string) ($r['texts_json'] ?? ''), true) ?: [];
        $r['titles'] = (array) ($texts['titles'] ?? []);
        $r['descriptions'] = (array) ($texts['descriptions'] ?? []);
        $r['checklist'] = json_decode((string) ($r['checklist_json'] ?? '[]'), true) ?: [];
        unset($r['texts_json'], $r['checklist_json']);
        $r['id'] = (string) $r['id'];
        $r['priority'] = (int) $r['priority'];

        return $r;
    }

    private function fmt(?\DateTimeInterface $date): ?string
    {
        return $date === null ? null : \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }
}
