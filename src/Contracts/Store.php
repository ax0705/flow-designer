<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

use FlowDesigner\Model\Definition;
use FlowDesigner\Model\Instance;
use FlowDesigner\Model\LogEntry;
use FlowDesigner\Model\Step;

/**
 * Where the engine keeps its state. The library ships PdoStore (MySQL, MariaDB, PostgreSQL, SQLite) and MemoryStore (tests);
 * implement this interface to keep processes in your own tables.
 *
 * All dates are UTC. Ids are strings (an integer id of your table is fine — cast it).
 */
interface Store
{
    // ---------------------------------------------------------------- definitions (read by the engine)

    /** The definition a tenant uses for this key now: published, enabled for the tenant. Null — not available. */
    public function findDefinition(string $tenant, string $key): ?Definition;

    /** A definition by id (any status: running processes keep the version they started with). */
    public function definitionById(string $id): ?Definition;

    /**
     * Published, enabled definitions of the tenant that start on this event.
     *
     * @return iterable<Definition>
     */
    public function definitionsTriggeredBy(string $tenant, string $event): iterable;

    // ---------------------------------------------------------------- instances

    public function insertInstance(Instance $instance): void;

    public function updateInstance(Instance $instance): void;

    public function findInstance(string $id): ?Instance;

    public function hasRunningInstance(string $tenant, string $key, string $subjectRef): bool;

    // ---------------------------------------------------------------- steps

    /** Save a new step and set its $id. */
    public function insertStep(Step $step): void;

    public function updateStep(Step $step): void;

    /** @return list<Step> Steps of the instance in the order they were created */
    public function steps(string $instanceId): array;

    public function findStep(string $instanceId, string $stepId): ?Step;

    /**
     * Active "task" and "wait" steps of running instances about this subject (they may react to an event).
     *
     * @return list<Step>
     */
    public function waitingSteps(string $tenant, string $subjectType, string $subjectRef): array;

    /**
     * Active "timer", "wait" and "action" steps whose wakeAt <= $now, of running, not paused instances, oldest first.
     *
     * @return list<Step>
     */
    public function dueSteps(\DateTimeImmutable $now, int $limit): array;

    /**
     * Active "task" steps whose escalateAt <= $now and escalatedAt is null, of running, not paused instances.
     *
     * @return list<Step>
     */
    public function dueEscalations(\DateTimeImmutable $now, int $limit): array;

    // ---------------------------------------------------------------- history

    public function addLog(LogEntry $entry): void;

    /** @return list<LogEntry> */
    public function log(string $instanceId): array;

    // ---------------------------------------------------------------- event de-duplication

    public function eventSeen(string $eventId): bool;

    public function rememberEvent(string $eventId, string $tenant, string $event): void;
}
