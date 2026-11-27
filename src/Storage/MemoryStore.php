<?php

declare(strict_types=1);

namespace FlowDesigner\Storage;

use FlowDesigner\Contracts\DefinitionStore;
use FlowDesigner\Contracts\Store;
use FlowDesigner\Model\Definition;
use FlowDesigner\Model\Instance;
use FlowDesigner\Model\LogEntry;
use FlowDesigner\Model\Step;

/** Keeps everything in memory: for tests and experiments. Objects are copied in and out, like a database would. */
final class MemoryStore implements Store, DefinitionStore
{
    /** @var array<string, Definition> */
    private array $definitions = [];

    /** @var array<string, Instance> */
    private array $instances = [];

    /** @var array<string, Step> */
    private array $steps = [];

    /** @var list<LogEntry> */
    private array $log = [];

    /** @var array<string, true> */
    private array $events = [];

    private int $seq = 0;

    // ---------------------------------------------------------------- definitions

    /** Add a published definition (shortcut for tests and code-defined processes). */
    public function addDefinition(Definition $definition): Definition
    {
        $definition = clone $definition;
        $definition->id ??= (string) ++$this->seq;
        $this->definitions[$definition->id] = $definition;

        return clone $definition;
    }

    public function findDefinition(string $tenant, string $key): ?Definition
    {
        $best = null;
        foreach ($this->definitions as $d) {
            if ($d->key !== $key || $d->status !== Definition::PUBLISHED || !$d->enabled || ($d->tenant !== null && $d->tenant !== $tenant)) {
                continue;
            }
            // The tenant's own definition wins over a shared one (tenant = null); then the newest version.
            if ($best === null || ($best->tenant === null && $d->tenant !== null) || ($best->tenant === $d->tenant && $d->version > $best->version)) {
                $best = $d;
            }
        }

        return $best === null ? null : clone $best;
    }

    public function definitionById(string $id): ?Definition
    {
        return isset($this->definitions[$id]) ? clone $this->definitions[$id] : null;
    }

    public function definitionsTriggeredBy(string $tenant, string $event): iterable
    {
        $keys = [];
        foreach ($this->definitions as $d) {
            if ($d->triggerEvent() === $event) {
                $keys[$d->key] = true;
            }
        }
        foreach (array_keys($keys) as $key) {
            $current = $this->findDefinition($tenant, (string) $key);
            if ($current !== null && $current->triggerEvent() === $event) {
                yield $current;
            }
        }
    }

    public function draft(string $tenant, string $key): ?Definition
    {
        foreach ($this->definitions as $d) {
            if ($d->tenant === $tenant && $d->key === $key && $d->status === Definition::DRAFT) {
                return clone $d;
            }
        }

        return null;
    }

    public function saveDraft(Definition $draft): void
    {
        $draft->status = Definition::DRAFT;
        $draft->id ??= (string) ++$this->seq;
        $this->definitions[$draft->id] = clone $draft;
    }

    public function deleteDraft(string $tenant, string $key): void
    {
        foreach ($this->definitions as $id => $d) {
            if ($d->tenant === $tenant && $d->key === $key && $d->status === Definition::DRAFT) {
                unset($this->definitions[$id]);
            }
        }
    }

    public function latestPublished(string $tenant, string $key): ?Definition
    {
        $best = null;
        foreach ($this->definitions as $d) {
            if ($d->tenant === $tenant && $d->key === $key && $d->status === Definition::PUBLISHED && ($best === null || $d->version > $best->version)) {
                $best = $d;
            }
        }

        return $best === null ? null : clone $best;
    }

    public function publish(Definition $definition): Definition
    {
        $version = 0;
        $enabled = true;
        foreach ($this->definitions as $id => $d) {
            if ($d->tenant === $definition->tenant && $d->key === $definition->key && $d->status !== Definition::DRAFT) {
                $version = max($version, $d->version);
                if ($d->status === Definition::PUBLISHED) {
                    $enabled = $d->enabled;
                    $d->status = Definition::ARCHIVED;
                }
            }
        }
        $this->deleteDraft((string) $definition->tenant, $definition->key);
        $new = clone $definition;
        $new->id = (string) ++$this->seq;
        $new->version = $version + 1;
        $new->status = Definition::PUBLISHED;
        $new->enabled = $enabled;
        $this->definitions[$new->id] = $new;

        return clone $new;
    }

    public function definitions(string $tenant): array
    {
        $out = [];
        foreach ($this->definitions as $d) {
            if ($d->tenant !== $tenant) {
                continue;
            }
            if ($d->status === Definition::PUBLISHED || ($d->status === Definition::DRAFT && $this->latestPublished($tenant, $d->key) === null)) {
                $out[$d->key] = clone $d;
            }
        }
        ksort($out);

        return array_values($out);
    }

    public function setEnabled(string $tenant, string $key, bool $enabled): void
    {
        foreach ($this->definitions as $d) {
            if ($d->tenant === $tenant && $d->key === $key) {
                $d->enabled = $enabled;
            }
        }
    }

    public function deleteDefinition(string $tenant, string $key): void
    {
        foreach ($this->definitions as $id => $d) {
            if ($d->tenant === $tenant && $d->key === $key) {
                unset($this->definitions[$id]);
            }
        }
    }

    // ---------------------------------------------------------------- instances

    public function insertInstance(Instance $instance): void
    {
        $this->instances[$instance->id] = clone $instance;
    }

    public function updateInstance(Instance $instance): void
    {
        $this->instances[$instance->id] = clone $instance;
    }

    public function findInstance(string $id): ?Instance
    {
        return isset($this->instances[$id]) ? clone $this->instances[$id] : null;
    }

    public function hasRunningInstance(string $tenant, string $key, string $subjectRef): bool
    {
        foreach ($this->instances as $i) {
            if ($i->tenant === $tenant && $i->key === $key && $i->subjectRef === $subjectRef && $i->isRunning()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<Instance> */
    public function instances(): array
    {
        return array_values(array_map(static fn (Instance $i) => clone $i, $this->instances));
    }

    // ---------------------------------------------------------------- steps

    public function insertStep(Step $step): void
    {
        $step->id = (string) ++$this->seq;
        $this->steps[$step->id] = clone $step;
    }

    public function updateStep(Step $step): void
    {
        if ($step->id !== null) {
            $this->steps[$step->id] = clone $step;
        }
    }

    public function steps(string $instanceId): array
    {
        $out = [];
        foreach ($this->steps as $step) {
            if ($step->instanceId === $instanceId) {
                $out[] = clone $step;
            }
        }
        usort($out, static fn (Step $a, Step $b) => (int) $a->id <=> (int) $b->id);

        return $out;
    }

    public function findStep(string $instanceId, string $stepId): ?Step
    {
        $step = $this->steps[$stepId] ?? null;

        return $step !== null && $step->instanceId === $instanceId ? clone $step : null;
    }

    public function waitingSteps(string $tenant, string $subjectType, string $subjectRef): array
    {
        $out = [];
        foreach ($this->steps as $step) {
            $i = $this->instances[$step->instanceId] ?? null;
            if ($i !== null && $step->isActive() && in_array($step->type, ['task', 'wait'], true) && $i->tenant === $tenant
                && $i->isRunning() && $i->subjectType === $subjectType && $i->subjectRef === $subjectRef) {
                $out[] = clone $step;
            }
        }

        return $out;
    }

    public function dueSteps(\DateTimeImmutable $now, int $limit): array
    {
        $out = array_values(array_filter($this->steps, function (Step $s) use ($now): bool {
            $i = $this->instances[$s->instanceId] ?? null;

            return $i !== null && $s->isActive() && in_array($s->type, ['timer', 'wait', 'action'], true) && $s->wakeAt !== null
                && $s->wakeAt <= $now && $i->isRunning() && !$i->isPaused();
        }));
        usort($out, static fn (Step $a, Step $b) => $a->wakeAt <=> $b->wakeAt);

        return array_map(static fn (Step $s) => clone $s, array_slice($out, 0, $limit));
    }

    public function dueEscalations(\DateTimeImmutable $now, int $limit): array
    {
        $out = array_values(array_filter($this->steps, function (Step $s) use ($now): bool {
            $i = $this->instances[$s->instanceId] ?? null;

            return $i !== null && $s->isActive() && $s->type === 'task' && $s->escalateAt !== null && $s->escalatedAt === null
                && $s->escalateAt <= $now && $i->isRunning() && !$i->isPaused();
        }));

        return array_map(static fn (Step $s) => clone $s, array_slice($out, 0, $limit));
    }

    // ---------------------------------------------------------------- history, events

    public function addLog(LogEntry $entry): void
    {
        $entry->id = (string) ++$this->seq;
        $this->log[] = clone $entry;
    }

    public function log(string $instanceId): array
    {
        return array_values(array_filter($this->log, static fn (LogEntry $e) => $e->instanceId === $instanceId));
    }

    public function eventSeen(string $eventId): bool
    {
        return isset($this->events[$eventId]);
    }

    public function rememberEvent(string $eventId, string $tenant, string $event): void
    {
        $this->events[$eventId] = true;
    }
}
