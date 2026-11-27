<?php

declare(strict_types=1);

namespace FlowDesigner;

use FlowDesigner\Actions\ActionContext;
use FlowDesigner\Actions\ActionResult;
use FlowDesigner\Contracts\Clock;
use FlowDesigner\Contracts\Directory;
use FlowDesigner\Contracts\IdGenerator;
use FlowDesigner\Contracts\Locker;
use FlowDesigner\Contracts\Notifier;
use FlowDesigner\Contracts\Store;
use FlowDesigner\Contracts\TaskGateway;
use FlowDesigner\Contracts\UserFilter;
use FlowDesigner\Locks\NullLocker;
use FlowDesigner\Model\Definition;
use FlowDesigner\Model\Instance;
use FlowDesigner\Model\LogEntry;
use FlowDesigner\Model\Step;
use FlowDesigner\Model\Subject;
use FlowDesigner\Support\Assignment;
use FlowDesigner\Support\Notification;
use FlowDesigner\Support\NullDirectory;
use FlowDesigner\Support\NullNotifier;
use FlowDesigner\Support\NullTaskGateway;
use FlowDesigner\Support\RandomIdGenerator;
use FlowDesigner\Support\SystemClock;
use FlowDesigner\Support\TaskFinished;
use FlowDesigner\Support\TaskRequest;
use FlowDesigner\Support\Texts;
use FlowDesigner\Support\Urls;
use FlowDesigner\Support\Translator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The process engine. It keeps no state between requests: everything is in the Store.
 *
 * Feed it with:
 *   - start($definitionOrKey, $tenant, $subject, $data)    — start a process by hand;
 *   - event($tenant, 'deal.won', $subject, $data)           — something happened: waiting processes move on, triggered ones start;
 *   - taskFinished(new TaskFinished($tenant, $key, 'done')) — a person finished a task the engine created;
 *   - tick()                                                — every minute (cron): timers, time limits, retries, reminders.
 *
 * Nodes:
 *   start, end (result); task (kind task|approval: assignee, fallback, due_hours, escalate, close_on — events close the task);
 *   wait (events {event: outcome}, timeout_hours → "timeout"); timer (days, hours); condition (rules, else);
 *   parallel / join; notify (to, title, body, channels); subprocess (process, wait); action (a system action with retries).
 * A line {from, to, on?} is followed when the node finished with outcome "on"; a line without "on" — for any other outcome.
 */
final class Engine
{
    private readonly Texts $texts;

    /** The engine closes tasks itself — their TaskFinished must not come back in. */
    private bool $closing = false;

    /** Instances starting a subprocess right now (the parent handles the child's end itself). @var array<string, true> */
    private array $starting = [];

    private int $lockDepth = 0;

    /** Subprocesses launched during the current call of the engine (reset when the outermost lock is taken). */
    private int $subprocessesLaunched = 0;


    /** Children to stop once the parent's lock is released (no cross-waiting locks). @var list<array{0: string, 1: string}> */
    private array $toCancel = [];

    /** @var array<string, ?Definition> */
    private array $definitions = [];

    public function __construct(
        private readonly Store $store,
        private readonly Config $config = new Config(),
        private readonly Catalog $catalog = new Catalog(),
        private readonly Directory $directory = new NullDirectory(),
        private readonly TaskGateway $tasks = new NullTaskGateway(),
        private readonly Notifier $notifier = new NullNotifier(),
        private readonly Locker $locker = new NullLocker(),
        private readonly Clock $clock = new SystemClock(),
        private readonly ?LoggerInterface $logger = null,
        ?Translator $translator = null,
        private readonly IdGenerator $ids = new RandomIdGenerator(),
    ) {
        $this->texts = new Texts($config, $translator ?? new Translator($config->fallbackLocale()));
    }

    public function texts(): Texts
    {
        return $this->texts;
    }

    public function store(): Store
    {
        return $this->store;
    }

    // ================================================================ starting and events

    /**
     * Start a process.
     *
     * @param Definition|string $definition A definition or its key (then the tenant's current version is used)
     * @param Subject|array{type: string, ref: string, label?: string, user?: string|int|null} $subject
     * @param array<string, mixed> $data Available in the schema as {data.*}
     */
    public function start(Definition|string $definition, string $tenant, Subject|array $subject, array $data = [], ?string $actorId = null, ?string $actorName = null): Instance
    {
        if (is_string($definition)) {
            $found = $this->store->findDefinition($tenant, $definition);
            if ($found === null) {
                throw new \InvalidArgumentException('No published, enabled process "' . $definition . '" for tenant "' . $tenant . '".');
            }
            $definition = $found;
        }
        $subject = $subject instanceof Subject ? $subject : Subject::fromArray($subject);
        if (!$subject->isValid()) {
            throw new \InvalidArgumentException('A subject needs "type" and "ref".');
        }

        return $this->launch($definition, $tenant, $subject, $data, $actorId, $actorName);
    }

    /**
     * Something happened in your application.
     *
     * @param Subject|array{type: string, ref: string, label?: string, user?: string|int|null} $subject Whom/what it is about
     * @param array<string, mixed> $data Event data ({data.*} for processes it starts, {last.*} for processes it moves on)
     * @param string|null $eventId Unique id of the event: the same event delivered twice is processed once
     * @return array{advanced: int, started: int, duplicate: bool}
     */
    public function event(string $tenant, string $event, Subject|array $subject, array $data = [], ?string $actorId = null, ?string $actorName = null, ?string $eventId = null): array
    {
        $result = ['advanced' => 0, 'started' => 0, 'duplicate' => false];
        $subject = $subject instanceof Subject ? $subject : Subject::fromArray($subject);
        if (!preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $event) || !$subject->isValid()) {
            return $result;
        }
        if ($eventId === null) {
            return $this->processEvent($tenant, $event, $subject, $data, $actorId, $actorName, $result);
        }
        // The same event delivered twice (even at the same moment, to two servers) is processed once; ids are per tenant.
        $key = substr(hash('sha256', $tenant . "\0" . $eventId), 0, 32);
        $this->locker->run('flow:e:' . $key, function () use ($key, $tenant, $event, $subject, $data, $actorId, $actorName, &$result): void {
            if ($this->store->eventSeen($key)) {
                $result['duplicate'] = true;

                return;
            }
            $result = $this->processEvent($tenant, $event, $subject, $data, $actorId, $actorName, $result);
            $this->store->rememberEvent($key, $tenant, $event);
        });

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @param array{advanced: int, started: int, duplicate: bool} $result
     * @return array{advanced: int, started: int, duplicate: bool}
     */
    private function processEvent(string $tenant, string $event, Subject $subject, array $data, ?string $actorId, ?string $actorName, array $result): array
    {
        $actorName = $actorName !== null ? mb_substr($actorName, 0, 160) : null;

        // 1) Who waits for this event for this subject.
        foreach ($this->store->waitingSteps($tenant, $subject->type, $subject->ref) as $step) {
            $instance = $this->store->findInstance($step->instanceId);
            $node = $instance !== null ? $this->definition($instance)?->node($step->node) : null;
            if ($instance === null || $node === null) {
                continue;
            }
            $outcome = $step->type === 'task' ? ($node['close_on'][$event] ?? null) : ($node['events'][$event] ?? null);
            if (!is_string($outcome) || $outcome === '') {
                continue;
            }
            $this->locked($instance->id, function (Instance $instance) use ($step, $outcome, $event, $actorId, $actorName, $data): void {
                $step = $this->store->findStep($instance->id, (string) $step->id);
                if ($step === null || !$step->isActive() || !$instance->isRunning()) {
                    return;
                }
                if ($instance->isPaused()) {
                    $this->defer($instance, $step->node, ['kind' => 'event', 'step' => $step->id, 'event' => $event, 'outcome' => $outcome,
                        'actor' => $actorId, 'name' => $actorName, 'data' => $data]);

                    return;
                }
                $this->applyEvent($instance, $step, $event, $outcome, $actorId, $actorName, $data);
            });
            $result['advanced']++;
        }

        // 2) Processes that start on this event.
        foreach ($this->store->definitionsTriggeredBy($tenant, $event) as $definition) {
            if ($definition->oncePerSubject() && $this->store->hasRunningInstance($tenant, $definition->key, $subject->ref)) {
                continue;
            }
            $this->launch($definition, $tenant, $subject, $data, $actorId, $actorName);
            $result['started']++;
        }

        return $result;
    }

    /** A person finished a task the engine created (outcome done, approved, returned, rejected, cancelled…). */
    public function taskFinished(TaskFinished $finished): bool
    {
        $prefix = preg_quote($this->config->taskKeyPrefix, '/');
        if ($this->closing || !preg_match('/^' . $prefix . ':([A-Za-z0-9_-]{1,64}):([a-z][a-z0-9_]{0,63})(?:~\d+)?(?::[A-Za-z0-9_.:@-]+)?$/', $finished->key, $m)) {
            return false;
        }
        $instance = $this->store->findInstance($m[1]);
        if ($instance === null || $instance->tenant !== $finished->tenant) {
            return false;
        }
        $handled = false;
        $this->locked($instance->id, function (Instance $instance) use ($finished, $m, &$handled): void {
            $step = $this->activeStep($instance, $m[2]);
            if ($step === null || !$instance->isRunning() || !in_array($finished->key, $step->tasks, true)) {
                return;
            }
            if (!$this->acceptsOutcome($instance, $step, $finished->outcome)) {
                $this->logger?->warning('flow-designer: task outcome not allowed for the step', ['key' => $finished->key, 'outcome' => mb_substr($finished->outcome, 0, 40)]);

                return;
            }
            $handled = true;
            if ($instance->isPaused()) {
                $this->defer($instance, $step->node, ['kind' => 'task', 'step' => $step->id, 'key' => $finished->key, 'outcome' => $finished->outcome,
                    'actor' => $finished->actorId, 'name' => $finished->actorName, 'note' => $finished->note, 'task' => $finished->taskId]);

                return;
            }
            $this->applyTaskFinished($instance, $step, $finished);
        });

        return $handled;
    }

    /**
     * Run every minute: timers and time limits fire, system actions are retried, overdue tasks are escalated (once).
     *
     * @return array{woken: int, escalated: int}
     */
    public function tick(int $limit = 500): array
    {
        $woken = 0;
        $escalated = 0;
        $now = $this->now();
        foreach ($this->store->dueSteps($now, $limit) as $due) {
            $this->locked($due->instanceId, function (Instance $instance) use ($due, &$woken): void {
                $step = $this->store->findStep($instance->id, (string) $due->id);
                if ($step === null || !$step->isActive() || !$instance->isRunning() || $instance->isPaused() || $step->wakeAt === null || $step->wakeAt > $this->now()) {
                    return;
                }
                if ($step->type === 'action') {
                    $this->run($instance, $this->attemptAction($instance, $step, null), null);
                } else {
                    $this->log($instance, $step->node, $step->type === 'timer' ? 'timer' : 'timeout');
                    $this->complete($instance, $step, $step->type === 'timer' ? 'done' : 'timeout', null);
                }
                $woken++;
            });
        }
        foreach ($this->store->dueEscalations($now, $limit) as $due) {
            $this->locked($due->instanceId, function (Instance $instance) use ($due, &$escalated): void {
                $step = $this->store->findStep($instance->id, (string) $due->id);
                if ($step === null || !$step->isActive() || $step->escalatedAt !== null || !$instance->isRunning() || $instance->isPaused()) {
                    return;
                }
                $this->escalate($instance, $step);
                $escalated++;
            });
        }

        return ['woken' => $woken, 'escalated' => $escalated];
    }

    // ================================================================ managing a running process

    /** Stop the process: active steps close, their tasks are cancelled, subprocesses stop too. */
    public function cancel(Instance|string $instance, ?string $actorId = null, ?string $actorName = null, ?string $tenant = null): bool
    {
        $done = false;
        $this->locked($this->idOf($instance), function (Instance $instance) use ($actorId, $actorName, $tenant, &$done): void {
            if (!$instance->isRunning() || ($tenant !== null && $instance->tenant !== $tenant)) {
                return;
            }
            $this->stopActive($instance, $this->texts->trans('log.cancelled_note', ['name' => $actorName ?: '—']));
            $context = $instance->context;
            unset($context['pending']);
            $instance->status = Instance::CANCELLED;
            $instance->finishedAt = $this->now();
            $instance->pausedAt = null;
            $instance->context = $context;
            $this->store->updateInstance($instance);
            $this->log($instance, null, 'cancelled', [], $actorId, $actorName);
            $this->notifyParent($instance);
            $done = true;
        });

        return $done;
    }

    /**
     * Pause: people's tasks stay open but the process does not move on — timers and reminders wait,
     * task decisions and events are kept and applied after resume().
     */
    public function pause(Instance|string $instance, ?string $actorId = null, ?string $actorName = null, ?string $tenant = null): bool
    {
        $done = false;
        $this->locked($this->idOf($instance), function (Instance $instance) use ($actorId, $actorName, $tenant, &$done): void {
            if (!$instance->isRunning() || $instance->isPaused() || ($tenant !== null && $instance->tenant !== $tenant)) {
                return;
            }
            $instance->pausedAt = $this->now();
            $instance->pausedBy = $actorId;
            $instance->pausedName = $actorName !== null ? mb_substr($actorName, 0, 160) : null;
            $this->store->updateInstance($instance);
            $this->log($instance, null, 'paused', [], $actorId, $actorName);
            $done = true;
        });

        return $done;
    }

    /** Resume: timers and reminders move by the paused time, kept decisions and events are applied in order. */
    public function resume(Instance|string $instance, ?string $actorId = null, ?string $actorName = null, ?string $tenant = null): bool
    {
        $done = false;
        $this->locked($this->idOf($instance), function (Instance $instance) use ($actorId, $actorName, $tenant, &$done): void {
            if (!$instance->isPaused() || $instance->pausedAt === null || ($tenant !== null && $instance->tenant !== $tenant)) {
                return;
            }
            $seconds = max(0, $this->now()->getTimestamp() - $instance->pausedAt->getTimestamp());
            foreach ($this->store->steps($instance->id) as $step) {
                if (!$step->isActive()) {
                    continue;
                }
                $step->wakeAt = $step->wakeAt?->modify('+' . $seconds . ' seconds');
                if ($step->escalatedAt === null) {
                    $step->escalateAt = $step->escalateAt?->modify('+' . $seconds . ' seconds');
                }
                $this->store->updateStep($step);
            }
            $context = $instance->context;
            $pending = array_values((array) ($context['pending'] ?? []));
            unset($context['pending']);
            $instance->pausedAt = null;
            $instance->pausedBy = null;
            $instance->pausedName = null;
            $instance->context = $context;
            $this->store->updateInstance($instance);
            $this->log($instance, null, 'resumed', ['deferred' => count($pending)], $actorId, $actorName);
            $done = true;

            foreach ($pending as $item) {
                if (!$instance->isRunning() || $instance->isPaused()) {
                    break;
                }
                $step = $this->store->findStep($instance->id, (string) ($item['step'] ?? ''));
                if ($step === null || !$step->isActive()) {
                    continue;
                }
                try {
                    match ($item['kind'] ?? '') {
                        'task' => $this->applyTaskFinished($instance, $step, new TaskFinished($instance->tenant, (string) ($item['key'] ?? ''),
                            (string) ($item['outcome'] ?? 'done'), isset($item['actor']) ? (string) $item['actor'] : null, $item['name'] ?? null, $item['note'] ?? null,
                            isset($item['task']) ? (string) $item['task'] : null)),
                        'child' => $this->finishSubprocessStep($instance, $step, (string) ($item['outcome'] ?? 'done'), (string) ($item['child'] ?? '')),
                        'event' => $this->applyEvent($instance, $step, (string) ($item['event'] ?? ''), (string) ($item['outcome'] ?? ''),
                            isset($item['actor']) ? (string) $item['actor'] : null, $item['name'] ?? null, (array) ($item['data'] ?? [])),
                        default => null,
                    };
                } catch (Throwable $e) {
                    $this->report($e);
                    $this->fail($instance, $step->node, 'error');
                }
            }
        });

        return $done;
    }

    /** "Retry now" for a system action step (from the process page): a task for people is closed, attempts start over. */
    public function retryAction(Instance|string $instance, string $nodeId, ?string $actorId = null, ?string $actorName = null, ?string $tenant = null): bool
    {
        $done = false;
        $this->locked($this->idOf($instance), function (Instance $instance) use ($nodeId, $actorId, $actorName, $tenant, &$done): void {
            $step = $this->activeStep($instance, $nodeId);
            if ($step === null || $step->type !== 'action' || !$instance->isRunning() || $instance->isPaused() || ($tenant !== null && $instance->tenant !== $tenant)) {
                return;
            }
            $this->closeTasks($instance, $step, 'cancelled', $this->texts->trans('engine.action.retried_note', ['name' => $actorName ?: '—']));
            $data = $step->data;
            $data['attempts'] = 0;
            unset($data['mode']);
            $step->data = $data;
            $step->tasks = [];
            $step->wakeAt = null;
            $this->store->updateStep($step);
            $this->log($instance, $nodeId, 'action_retry_now', [], $actorId, $actorName);
            $this->run($instance, $this->attemptAction($instance, $step, $actorId), $actorId);
            $done = true;
        });

        return $done;
    }

    /** The definition an instance follows (the version it started with). */
    public function definition(Instance $instance): ?Definition
    {
        if (!array_key_exists($instance->definitionId, $this->definitions)) {
            $this->definitions[$instance->definitionId] = $this->store->definitionById($instance->definitionId);
        }

        return $this->definitions[$instance->definitionId];
    }

    // ================================================================ execution

    /** @param array<string, mixed> $data @param array<string, mixed>|null $parent */
    private function launch(Definition $definition, string $tenant, Subject $subject, array $data, ?string $actorId, ?string $actorName, ?array $parent = null): Instance
    {
        $context = ['data' => $data, 'vars' => ['actor' => $actorId, 'actor_name' => $actorName]];
        if ($parent !== null) {
            $context += ['parent' => ['id' => $parent['id'], 'step' => $parent['step'], 'wait' => $parent['wait']],
                'depth' => $parent['depth'], 'chain' => $parent['chain']];
        }
        $instance = new Instance(
            id: $this->ids->next(), tenant: $tenant, definitionId: (string) $definition->id, key: $definition->key, version: $definition->version,
            subjectType: $subject->type, subjectRef: $subject->ref, subjectLabel: $subject->label !== '' ? $subject->label : null, subjectUser: $subject->user,
            context: $context, startedBy: $actorId, startedName: $actorName !== null ? mb_substr($actorName, 0, 160) : null, startedAt: $this->now(),
        );
        $this->definitions[(string) $definition->id] = $definition;
        $this->store->insertInstance($instance);
        $this->log($instance, null, 'started', ['event' => $definition->triggerEvent() ?? 'manual'], $actorId, $actorName);
        $this->locked($instance->id, function (Instance $instance) use ($definition, $actorId): void {
            $start = $definition->startNode();
            if ($start === null) {
                $this->fail($instance, null, 'no_start');

                return;
            }
            $this->run($instance, [$start], $actorId);
        });

        return $this->store->findInstance($instance->id) ?? $instance;
    }

    private function complete(Instance $instance, Step $step, string $outcome, ?string $actorId): void
    {
        $step->status = Step::DONE;
        $step->outcome = mb_substr($outcome, 0, 32);
        $step->finishedAt = $this->now();
        $step->wakeAt = null;
        $this->store->updateStep($step);
        $this->run($instance, $this->next($instance, $step->node, $outcome), $actorId);
    }

    /** @param list<string> $queue */
    private function run(Instance $instance, array $queue, ?string $actorId): void
    {
        $count = 0;
        while ($queue !== [] && $instance->isRunning()) {
            if (++$count > max(10, $this->config->maxStepsPerRun)) {
                $this->fail($instance, null, 'loop');

                return;
            }
            $nodeId = array_shift($queue);
            $node = $this->definition($instance)?->node($nodeId);
            if ($node === null) {
                $this->fail($instance, $nodeId, 'unknown_node');

                return;
            }
            try {
                $queue = array_merge($queue, $this->activate($instance, $nodeId, $node, $actorId));
            } catch (Throwable $e) {
                $this->report($e);
                $this->fail($instance, $nodeId, 'error');

                return;
            }
        }
        if ($instance->isRunning() && !$this->hasActiveSteps($instance)) {
            $instance->status = Instance::COMPLETED;
            $instance->finishedAt = $this->now();
            $instance->result ??= 'done';
            $this->store->updateInstance($instance);
            $this->log($instance, null, 'completed', ['result' => $instance->result]);
        }
        if (!$instance->isRunning()) {
            $this->notifyParent($instance);
        }
    }

    /**
     * Enter a node. Instant nodes return where to go next; a task, wait, timer, subprocess or action stays active.
     *
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function activate(Instance $instance, string $nodeId, array $node, ?string $actorId): array
    {
        $type = (string) ($node['type'] ?? '');
        $context = $this->context($instance);

        switch ($type) {
            case 'start':
                $this->instantStep($instance, $nodeId, $type, 'done');

                return $this->next($instance, $nodeId, 'done');

            case 'task':
                return $this->activateTask($instance, $nodeId, $node, $actorId, $context);

            case 'wait':
                $hours = (float) ($node['timeout_hours'] ?? 0);
                $this->openStep($instance, $nodeId, $type, wakeAt: $hours > 0 ? $this->later((int) round($hours * 60)) : null);

                return [];

            case 'timer':
                $minutes = (int) ($node['minutes'] ?? 0) + (int) round(((float) ($node['hours'] ?? 0)) * 60) + (int) ($node['days'] ?? 0) * 1440;
                $this->openStep($instance, $nodeId, $type, wakeAt: $this->later(max(1, $minutes)));

                return [];

            case 'condition':
                $outcome = Conditions::evaluate((array) ($node['rules'] ?? []), $context, (string) ($node['else'] ?? 'else'));
                $this->instantStep($instance, $nodeId, $type, $outcome);

                return $this->next($instance, $nodeId, $outcome);

            case 'parallel':
                $this->instantStep($instance, $nodeId, $type, 'done');

                return array_values(array_unique(array_map(static fn (array $e) => (string) $e['to'],
                    array_filter($this->definition($instance)?->edges() ?? [], static fn (array $e) => ($e['from'] ?? '') === $nodeId))));

            case 'join':
                $incoming = count(array_filter($this->definition($instance)?->edges() ?? [], static fn (array $e) => ($e['to'] ?? '') === $nodeId));
                $step = $this->activeStep($instance, $nodeId) ?? $this->openStep($instance, $nodeId, $type, data: ['arrived' => 0]);
                $arrived = (int) ($step->data['arrived'] ?? 0) + 1;
                $step->data = ['arrived' => $arrived];
                if ($arrived < max(1, $incoming)) {
                    $this->store->updateStep($step);

                    return [];
                }
                $step->status = Step::DONE;
                $step->outcome = 'done';
                $step->finishedAt = $this->now();
                $this->store->updateStep($step);

                return $this->next($instance, $nodeId, 'done');

            case 'notify':
                $recipients = $this->resolve($instance, (array) ($node['to'] ?? []), $this->lastActor($instance, $actorId))->users;
                $sent = $recipients !== [] && $this->notifier->send(new Notification(
                    $instance->tenant, $recipients, $this->texts->all($node['title'] ?? '', $context), $this->texts->all($node['body'] ?? '', $context),
                    $this->url($node['url'] ?? null, $context), $this->texts->all('flow::engine.open'),
                    array_values(array_intersect((array) ($node['channels'] ?? []), array_keys($this->catalog->channels()))) ?: [array_key_first($this->catalog->channels())],
                    'notify', $instance->id, $nodeId,
                ));
                $this->instantStep($instance, $nodeId, $type, $sent ? 'sent' : 'skipped', ['recipients' => count($recipients)]);

                return $this->next($instance, $nodeId, 'done');

            case 'subprocess':
                return $this->activateSubprocess($instance, $nodeId, $node, $actorId);

            case 'action':
                return $this->attemptAction($instance, $this->openStep($instance, $nodeId, 'action', data: ['attempts' => 0]), $actorId);

            case 'end':
                $this->instantStep($instance, $nodeId, $type, 'done');
                $this->stopActive($instance, $this->texts->trans('log.process_ended'));
                $instance->status = Instance::COMPLETED;
                $instance->result = mb_substr((string) ($node['result'] ?? 'done'), 0, 32);
                $instance->finishedAt = $this->now();
                $this->store->updateInstance($instance);
                $this->log($instance, $nodeId, 'completed', ['result' => $instance->result]);

                return [];
        }

        $this->fail($instance, $nodeId, 'unknown_type');

        return [];
    }

    /** @param array<string, mixed> $node @param array<string, mixed> $context @return list<string> */
    private function activateTask(Instance $instance, string $nodeId, array $node, ?string $actorId, array $context, ?Step $step = null): array
    {
        $actor = $this->lastActor($instance, $actorId);
        $who = $this->resolve($instance, (array) ($node['assignee'] ?? []), $actor);
        if ($who->isEmpty() && !empty($node['fallback'])) {
            $who = $this->resolve($instance, (array) $node['fallback'], $actor);
        }
        if ($who->isEmpty() && $this->config->defaultAssignee !== []) {
            $who = $this->resolve($instance, $this->config->defaultAssignee, $actor);
        }

        $now = $this->now();
        $step ??= $this->openStep($instance, $nodeId, 'task',
            escalateAt: !empty($node['escalate']['after_hours']) ? $this->later((int) round(((float) $node['escalate']['after_hours']) * 60)) : null);
        $base = $this->config->taskKeyPrefix . ':' . $instance->id . ':' . $nodeId;
        // Back on the same step (e.g. "returned for rework") — a new task, not the old key.
        $visits = $this->visits($instance, $nodeId);
        if ($visits > 1) {
            $base .= '~' . $visits;
        }
        $targets = $who->queue !== null && $who->queue !== '' ? [[$base, null, $who->queue]]
            : (count($who->users) === 1 ? [[$base, $who->users[0], null]] : array_map(static fn (string $id) => [$base . ':' . $id, $id, null], $who->users));

        $process = $this->texts->of($this->definition($instance)?->name ?? '');
        $titles = array_filter($this->texts->all($node['title'] ?? $node['name'] ?? '', $context), static fn ($t) => $t !== '');
        $descriptions = array_filter($this->texts->all($node['description'] ?? '', $context), static fn ($t) => $t !== '');
        $title = $this->texts->of($node['title'] ?? $node['name'] ?? '', $context);
        $about = $this->texts->of($node['description'] ?? '', $context);
        $dueHours = (float) ($node['due_hours'] ?? 0);
        $keys = [];
        foreach ($targets as [$key, $user, $queue]) {
            $ok = $this->tasks->open(new TaskRequest(
                tenant: $instance->tenant, key: $key, assignee: $user, queue: $queue,
                title: $title !== '' ? $title : $process, description: $about,
                titles: count(array_unique($titles)) > 1 ? $titles : [], descriptions: count(array_unique($descriptions)) > 1 ? $descriptions : [],
                kind: ($node['kind'] ?? '') === 'approval' ? 'approval' : 'task', priority: max(1, min(4, (int) ($node['priority'] ?? 2))),
                dueAt: $dueHours > 0 ? $now->modify('+' . (int) round($dueHours * 60) . ' minutes') : null,
                url: $this->url($node['url'] ?? null, $context),
                checklist: array_values(array_filter(array_map(fn ($item) => $this->texts->of($item, $context), (array) ($node['checklist'] ?? [])), static fn ($t) => $t !== '')),
                instanceId: $instance->id, processName: $process, node: $nodeId,
                subjectType: $instance->subjectType, subjectRef: $instance->subjectRef, subjectLabel: $instance->subjectLabel,
            ));
            if ($ok) {
                $keys[] = $key;
            }
        }
        if ($keys === []) {
            $step->status = Step::FAILED;
            $step->finishedAt = $this->now();
            $this->store->updateStep($step);
            $this->fail($instance, $nodeId, 'no_assignee');

            return [];
        }
        $step->tasks = $keys;
        $this->store->updateStep($step);
        $this->log($instance, $nodeId, 'task_created', ['count' => count($keys), 'queue' => $who->queue !== null]);

        return [];
    }

    private function applyTaskFinished(Instance $instance, Step $step, TaskFinished $finished): void
    {
        if ($finished->outcome === 'cancelled') {
            // One copy cancelled — wait for the others; all cancelled — the step is "cancelled".
            $data = $step->data;
            $data['cancelled'] = array_values(array_unique(array_merge((array) ($data['cancelled'] ?? []), [$finished->key])));
            $step->data = $data;
            $this->store->updateStep($step);
            if (count(array_diff($step->tasks, $data['cancelled'])) > 0) {
                return;
            }
        } else {
            $this->closeTasks($instance, $step, 'cancelled', $this->texts->trans('log.done_by_other', ['name' => $finished->actorName ?: '—']), except: $finished->key);
        }
        $this->remember($instance, $finished->actorId, $finished->actorName, []);
        $this->log($instance, $step->node, 'task_finished', ['outcome' => $finished->outcome, 'task' => $finished->taskId], $finished->actorId, $finished->actorName);
        // A failed system action done by hand → "done"; the task cancelled → the "failed" line.
        $outcome = $step->type === 'action' ? ($finished->outcome === 'cancelled' ? 'failed' : 'done') : $finished->outcome;
        $this->complete($instance, $step, $outcome, $finished->actorId);
    }

    /** @param array<string, mixed> $data */
    private function applyEvent(Instance $instance, Step $step, string $event, string $outcome, ?string $actorId, ?string $actorName, array $data): void
    {
        $this->remember($instance, $actorId, $actorName, $data);
        $this->log($instance, $step->node, 'event', ['event' => $event, 'outcome' => $outcome], $actorId, $actorName);
        $this->closeTasks($instance, $step, 'done', $this->texts->trans('log.closed_by_event', ['event' => $this->eventLabel($event)]));
        $this->complete($instance, $step, $outcome, $actorId);
    }

    private function escalate(Instance $instance, Step $step): void
    {
        $node = $this->definition($instance)?->node($step->node) ?? [];
        $to = (array) ($node['escalate']['to'] ?? []);
        $recipients = $this->resolve($instance, $to !== [] ? $to : $this->config->defaultAssignee)->users;
        if ($recipients !== []) {
            $context = $this->context($instance);
            $step2 = $this->texts->all($node['name'] ?? $step->node);
            $process = $this->texts->all($this->definition($instance)?->name ?? '');
            $titles = [];
            $bodies = [];
            foreach ($this->config->locales as $locale) {
                $vars = $context + ['step' => $step2[$locale] ?? $step->node, 'process' => $process[$locale] ?? ''];
                $titles[$locale] = Texts::fill($this->texts->trans('engine.escalated_title', [], $locale), $vars);
                $bodies[$locale] = Texts::fill($this->texts->trans('engine.escalated_body', [], $locale), $vars);
            }
            $this->notifier->send(new Notification($instance->tenant, $recipients, $titles, $bodies, $this->runUrl($instance),
                $this->texts->all('flow::engine.open'), array_keys($this->catalog->channels()), 'escalation', $instance->id, $step->node));
        }
        $step->escalatedAt = $this->now();
        $this->store->updateStep($step);
        $this->log($instance, $step->node, 'escalated', ['recipients' => count($recipients)]);
    }

    // ================================================================ system actions

    /**
     * One attempt of a system action. Returns where to go next (the step is closed), or [] — the step waits for a retry or for people.
     *
     * @return list<string>
     */
    private function attemptAction(Instance $instance, Step $step, ?string $actorId): array
    {
        $node = $this->definition($instance)?->node($step->node) ?? [];
        $key = (string) ($node['action'] ?? '');
        $action = $this->catalog->actions()->get($key);
        $data = $step->data;
        $attempt = (int) ($data['attempts'] ?? 0) + 1;
        if ($action === null) {
            $result = ActionResult::fail($this->texts->trans('engine.action.unknown', ['key' => $key]));
        } else {
            $context = $this->context($instance);
            $params = [];
            $invalid = null;
            foreach ($action->params($instance->tenant, $this->config->locale) as $param) {
                $value = $node['params'][$param['name']] ?? ($param['default'] ?? null);
                $type = (string) ($param['type'] ?? 'text');
                if ($type === 'select' && $value !== null && $value !== '' && !empty($param['options'])
                    && !in_array((string) $value, array_map(static fn ($o) => (string) ($o['value'] ?? ''), (array) $param['options']), true)) {
                    $invalid = (string) ($param['label'] ?? $param['name']);   // only this tenant's options, never a value typed into the schema
                }
                $params[$param['name']] = match ($type) {
                    'text', 'textarea' => is_string($value) ? Texts::fill($value, $context) : $value,
                    'number' => is_numeric($value) ? $value + 0 : null,
                    'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                    default => $value,
                };
            }
            $vars = (array) ($instance->context['vars'] ?? []);
            if ($invalid !== null) {
                $result = ActionResult::fail($this->texts->trans('engine.action.param_invalid', ['field' => $invalid]));
            } else try {
                $result = $action->run(new ActionContext(
                    $instance->tenant, $instance->id, $step->node, $this->visits($instance, $step->node), $attempt, $instance->subject(),
                    $instance->data(), $params, $this->lastActor($instance, $actorId),
                    isset($vars['actor_name']) ? (string) $vars['actor_name'] : null, $this->runUrl($instance), $this->config->taskKeyPrefix, $this->config->locale,
                ));
            } catch (Throwable $e) {
                $this->report($e);
                $result = ActionResult::retry($this->texts->trans('engine.action.crashed'));
            }
        }
        $data['attempts'] = $attempt;
        $data['last_error'] = $result->error;

        if ($result->status === ActionResult::DONE) {
            $outcome = preg_match(Schema::OUTCOME, $result->outcome) ? $result->outcome : 'done';
            $step->status = Step::DONE;
            $step->outcome = $outcome;
            $step->data = $data;
            $step->wakeAt = null;
            $step->finishedAt = $this->now();
            $this->store->updateStep($step);
            if ($result->data !== []) {
                $this->remember($instance, null, null, $result->data);
            }
            $this->log($instance, $step->node, 'action_done', ['outcome' => $outcome, 'attempt' => $attempt]);

            return $this->next($instance, $step->node, $outcome);
        }
        $retries = max(0, (int) ($node['retries'] ?? 3));
        if ($result->status === ActionResult::RETRY && $attempt <= $retries) {
            $minutes = max(1, (int) ($node['retry_minutes'] ?? 5)) * $attempt;
            $step->data = $data;
            $step->wakeAt = $this->later($minutes);
            $this->store->updateStep($step);
            $this->log($instance, $step->node, 'action_retry', ['attempt' => $attempt, 'error' => $result->error, 'minutes' => $minutes]);

            return [];
        }

        // Did not work: the "failed" line, or a task for people so the process does not stop silently.
        $this->log($instance, $step->node, 'action_failed', ['attempt' => $attempt, 'error' => $result->error]);
        if (($node['on_fail'] ?? 'task') === 'line') {
            $step->status = Step::DONE;
            $step->outcome = 'failed';
            $step->data = $data;
            $step->wakeAt = null;
            $step->finishedAt = $this->now();
            $this->store->updateStep($step);

            return $this->next($instance, $step->node, 'failed');
        }
        $data['mode'] = 'people';
        $step->data = $data;
        $step->wakeAt = null;
        $this->store->updateStep($step);
        $title = $action !== null ? (string) ($action->describe($this->config->locale)['title'] ?? $key) : $key;
        $this->remember($instance, null, null, ['action' => $title, 'error' => (string) $result->error]);

        return $this->activateTask($instance, $step->node, [
            'kind' => 'task', 'priority' => 3, 'due_hours' => 24,
            'title' => 'flow::engine.action.task_title', 'description' => 'flow::engine.action.task_text',
            'assignee' => !empty($node['fallback']) ? (array) $node['fallback'] : $this->config->defaultAssignee,
            'url' => $this->runUrl($instance),
        ], $actorId, $this->context($instance), $step);
    }

    // ================================================================ subprocesses

    /** @param array<string, mixed> $node @return list<string> */
    private function activateSubprocess(Instance $instance, string $nodeId, array $node, ?string $actorId): array
    {
        $key = (string) ($node['process'] ?? '');
        $chain = array_values((array) ($instance->context['chain'] ?? [$instance->key]));
        $depth = (int) ($instance->context['depth'] ?? 0);
        $definition = $key === '' ? null : $this->store->findDefinition($instance->tenant, $key);
        if ($definition === null) {
            $this->fail($instance, $nodeId, 'subprocess_unavailable');

            return [];
        }
        if (in_array($key, $chain, true) || $depth >= $this->config->maxSubprocessDepth) {
            $this->fail($instance, $nodeId, 'subprocess_loop');

            return [];
        }
        if (++$this->subprocessesLaunched > max(1, $this->config->maxSubprocessesPerCall)) {
            $this->fail($instance, $nodeId, 'subprocess_limit');

            return [];
        }
        $wait = ($node['wait'] ?? true) !== false;
        $step = $this->openStep($instance, $nodeId, 'subprocess');
        $vars = (array) ($instance->context['vars'] ?? []);
        $this->starting[$instance->id] = true;
        try {
            $child = $this->launch($definition, $instance->tenant, $instance->subject(), $instance->data(), $this->lastActor($instance, $actorId),
                isset($vars['actor_name']) ? (string) $vars['actor_name'] : null,
                ['id' => $instance->id, 'step' => $step->id, 'wait' => $wait, 'depth' => $depth + 1, 'chain' => [...$chain, $key]]);
        } finally {
            unset($this->starting[$instance->id]);
        }
        $step->data = ['child' => $child->id, 'process' => $key];
        $this->store->updateStep($step);
        $this->log($instance, $nodeId, 'subprocess_started', ['process' => $key, 'child' => $child->id, 'name' => $definition->name]);

        if (!$wait) {
            $step->status = Step::DONE;
            $step->outcome = 'launched';
            $step->finishedAt = $this->now();
            $this->store->updateStep($step);

            return $this->next($instance, $nodeId, 'launched');
        }
        if (!$child->isRunning()) {
            $outcome = $this->childOutcome($child);
            $step->status = Step::DONE;
            $step->outcome = mb_substr($outcome, 0, 32);
            $step->finishedAt = $this->now();
            $this->store->updateStep($step);
            $this->log($instance, $nodeId, 'subprocess_finished', ['outcome' => $outcome, 'child' => $child->id]);

            return $this->next($instance, $nodeId, $outcome);
        }

        return [];
    }

    private function finishSubprocessStep(Instance $instance, Step $step, string $outcome, string $child): void
    {
        $this->log($instance, $step->node, 'subprocess_finished', ['outcome' => $outcome, 'child' => $child]);
        $this->complete($instance, $step, $outcome, null);
    }

    private function childOutcome(Instance $child): string
    {
        return match ($child->status) {
            Instance::COMPLETED => (string) ($child->result ?: 'done'),
            Instance::CANCELLED => 'cancelled',
            default => 'failed',
        };
    }

    /** A child process ended — a waiting parent moves on (or, if paused, after resume). */
    private function notifyParent(Instance $child): void
    {
        $parent = $child->parent();
        if ($parent === null || empty($parent['wait']) || $child->isRunning()) {
            return;
        }
        $parentId = (string) ($parent['id'] ?? $parent['slug'] ?? '');
        if ($parentId === '' || isset($this->starting[$parentId])) {
            return;
        }
        $outcome = $this->childOutcome($child);
        $this->locked($parentId, function (Instance $instance) use ($parent, $outcome, $child): void {
            $step = $this->store->findStep($instance->id, (string) ($parent['step'] ?? ''));
            if ($step === null || !$step->isActive() || !$instance->isRunning()) {
                return;
            }
            if ($instance->isPaused()) {
                $this->defer($instance, $step->node, ['kind' => 'child', 'step' => $step->id, 'outcome' => $outcome, 'child' => $child->id]);

                return;
            }
            $this->finishSubprocessStep($instance, $step, $outcome, $child->id);
        });
    }

    // ================================================================ helpers

    /** @return list<string> Where to go from a node after an outcome: the exact line, otherwise lines without "on". */
    private function next(Instance $instance, string $nodeId, string $outcome): array
    {
        return self::nextNodes($this->definition($instance)?->edges() ?? [], $nodeId, $outcome);
    }

    /**
     * @param list<array<string, mixed>> $edges
     * @return list<string>
     */
    public static function nextNodes(array $edges, string $nodeId, string $outcome): array
    {
        return array_values(array_map(static fn (array $e) => (string) $e['to'], self::chosenEdges($edges, $nodeId, $outcome)));
    }

    /**
     * Lines followed from a node after an outcome (keys are the line indexes).
     *
     * @param list<array<string, mixed>> $edges
     * @return array<int, array<string, mixed>>
     */
    public static function chosenEdges(array $edges, string $nodeId, string $outcome): array
    {
        $mine = array_filter($edges, static fn (array $e) => ($e['from'] ?? '') === $nodeId);
        $exact = array_filter($mine, static fn (array $e) => ($e['on'] ?? null) === $outcome);

        return $exact !== [] ? $exact : array_filter($mine, static fn (array $e) => !isset($e['on']) || $e['on'] === '*' || $e['on'] === '');
    }

    /** @param array<string, mixed> $who */
    private function resolve(Instance $instance, array $who, ?string $actorId = null): Assignment
    {
        $limit = max(1, $this->config->maxAssignees);
        $selectors = array_diff_key($who, array_flip(Schema::RESERVED_WHO));
        foreach ($this->catalog->selectors() as $key => $selector) {
            // A selector with declared options takes only one of them (the values are this application's, not the schema's).
            if (isset($selectors[$key]) && $selector['type'] === 'select' && $selector['options'] !== []
                && !in_array((string) $selectors[$key], array_map(static fn ($o) => (string) ($o['value'] ?? ''), $selector['options']), true)) {
                unset($selectors[$key]);
            }
        }
        $found = $selectors !== [] ? $this->directory->resolve($instance->tenant, $selectors, $instance, $limit) : Assignment::nobody();
        if ($found->queue !== null && $found->queue !== '') {
            return $found;
        }
        $users = $found->users;
        if (!empty($who['subject']) && $instance->subjectUser !== null && $instance->subjectUser !== '') {
            $users[] = $instance->subjectUser;
        }
        if (!empty($who['actor']) && $actorId !== null && $actorId !== '' && $actorId !== '0') {
            $users[] = $actorId;
        }
        $named = [];
        foreach ((array) ($who['users'] ?? []) as $id) {
            if (is_scalar($id) && (string) $id !== '' && (string) $id !== '0') {
                $named[] = (string) $id;
            }
        }
        if ($named !== [] && $this->directory instanceof UserFilter) {
            $named = array_map('strval', $this->directory->allowedUsers($instance->tenant, array_values(array_unique($named))));
        }
        array_push($users, ...$named);

        return new Assignment(array_slice(array_values(array_unique(array_map('strval', $users))), 0, $limit));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function openStep(Instance $instance, string $nodeId, string $type, array $data = [], ?\DateTimeImmutable $wakeAt = null, ?\DateTimeImmutable $escalateAt = null): Step
    {
        $this->log($instance, $nodeId, 'step', ['type' => $type]);
        $step = new Step(null, $instance->id, $nodeId, $type, Step::ACTIVE, null, [], $data, $wakeAt, $escalateAt, null, $this->now());
        $this->store->insertStep($step);

        return $step;
    }

    /** @param array<string, mixed> $data */
    private function instantStep(Instance $instance, string $nodeId, string $type, string $outcome, array $data = []): void
    {
        $now = $this->now();
        $this->store->insertStep(new Step(null, $instance->id, $nodeId, $type, Step::DONE, mb_substr($outcome, 0, 32), [], $data, null, null, null, $now, $now));
    }

    private function activeStep(Instance $instance, string $nodeId): ?Step
    {
        $found = null;
        foreach ($this->store->steps($instance->id) as $step) {
            if ($step->node === $nodeId && $step->isActive()) {
                $found = $step;
            }
        }

        return $found;
    }

    private function hasActiveSteps(Instance $instance): bool
    {
        foreach ($this->store->steps($instance->id) as $step) {
            if ($step->isActive()) {
                return true;
            }
        }

        return false;
    }

    private function visits(Instance $instance, string $nodeId): int
    {
        return count(array_filter($this->store->steps($instance->id), static fn (Step $s) => $s->node === $nodeId));
    }

    private function closeTasks(Instance $instance, Step $step, string $status, string $note, ?string $except = null): void
    {
        $this->closing = true;
        try {
            foreach ($step->tasks as $key) {
                if ($key !== $except) {
                    $this->tasks->close($instance->tenant, $key, $status, $note);
                }
            }
        } finally {
            $this->closing = false;
        }
    }

    private function stopActive(Instance $instance, string $note): void
    {
        foreach ($this->store->steps($instance->id) as $step) {
            if (!$step->isActive()) {
                continue;
            }
            $this->closeTasks($instance, $step, 'cancelled', $note);
            $step->status = Step::CANCELLED;
            $step->finishedAt = $this->now();
            $step->wakeAt = null;
            $this->store->updateStep($step);
            if ($step->type === 'subprocess' && !empty($step->data['child'])) {
                $this->toCancel[] = [$instance->tenant, (string) $step->data['child']];
            }
        }
    }

    private function fail(Instance $instance, ?string $nodeId, string $reason): void
    {
        $this->stopActive($instance, $this->texts->trans('log.process_failed'));
        $instance->status = Instance::FAILED;
        $instance->result = mb_substr($reason, 0, 32);
        $instance->finishedAt = $this->now();
        $this->store->updateInstance($instance);
        $this->log($instance, $nodeId, 'failed', ['reason' => $reason]);
        $this->notifyParent($instance);
    }

    /** @param array<string, mixed> $item */
    private function defer(Instance $instance, string $nodeId, array $item): void
    {
        $context = $instance->context;
        $pending = array_values((array) ($context['pending'] ?? []));
        if (count($pending) >= $this->config->maxPending) {
            return;
        }
        $pending[] = $item + ['at' => $this->now()->format(DATE_ATOM)];
        $context['pending'] = $pending;
        $instance->context = $context;
        $this->store->updateInstance($instance);
        $this->log($instance, $nodeId, 'deferred', ['kind' => $item['kind'] ?? null, 'outcome' => $item['outcome'] ?? null],
            isset($item['actor']) ? (string) $item['actor'] : null, $item['name'] ?? null);
    }

    /** Remember who acted last ({vars.actor}) and the data of the last event/action ({last.*}). @param array<string, mixed> $data */
    private function remember(Instance $instance, ?string $actorId, ?string $actorName, array $data): void
    {
        $context = $instance->context;
        if ($actorId !== null) {
            $context['vars']['actor'] = $actorId;
            $context['vars']['actor_name'] = $actorName;
        }
        if ($data !== []) {
            $context['last'] = $data;
        }
        $instance->context = $context;
        $this->store->updateInstance($instance);
    }

    private function lastActor(Instance $instance, ?string $actorId): ?string
    {
        if ($actorId !== null) {
            return $actorId;
        }
        $actor = $instance->context['vars']['actor'] ?? null;

        return $actor === null || $actor === '' ? null : (string) $actor;
    }

    /** Placeholders: {subject}, {data.*}, {vars.*}, {last.*}. @return array<string, mixed> */
    private function context(Instance $instance): array
    {
        return ['subject' => (string) $instance->subjectLabel, 'data' => $instance->data(),
            'vars' => (array) ($instance->context['vars'] ?? []), 'last' => (array) ($instance->context['last'] ?? [])];
    }

    /** A link in a task or message: only https:// or a relative path. @param array<string, mixed> $context */
    private function url(mixed $template, array $context): ?string
    {
        if (!is_string($template) || $template === '') {
            return null;
        }
        $url = trim(Texts::fill($template, $context));

        return Urls::safe($url) ? $url : null;
    }

    private function runUrl(Instance $instance): ?string
    {
        if ($this->config->runUrl === null) {
            return null;
        }
        try {
            return ($this->config->runUrl)($instance);
        } catch (Throwable) {
            return null;
        }
    }

    private function eventLabel(string $event): string
    {
        $label = $this->catalog->events()[$event]['label'] ?? null;

        return $label === null ? $event : $this->texts->of($label);
    }

    /** @param array<string, mixed> $data */
    private function log(Instance $instance, ?string $nodeId, string $type, array $data = [], ?string $userId = null, ?string $userName = null): void
    {
        $this->store->addLog(new LogEntry($instance->id, $nodeId, $type, $data, $userId, $userName !== null ? mb_substr($userName, 0, 160) : null, $this->now()));
    }

    /** One process is changed by one worker at a time. */
    private function locked(string $instanceId, callable $callback): void
    {
        if ($this->lockDepth === 0) {
            $this->subprocessesLaunched = 0;
        }
        $this->lockDepth++;
        try {
            $this->locker->run('flow:i:' . $instanceId, function () use ($instanceId, $callback): void {
                $instance = $this->store->findInstance($instanceId);
                if ($instance !== null) {
                    $callback($instance);
                }
            });
        } finally {
            $this->lockDepth--;
        }
        // The parent stopped — stop its subprocesses now, without holding the parent's lock (a child, ending, locks its parent).
        while ($this->lockDepth === 0 && $this->toCancel !== []) {
            [, $id] = array_shift($this->toCancel);
            $this->cancel($id, null, $this->texts->trans('run.parent_stopped'));
        }
    }

    /** What a person may decide on this step: done (task), approved / returned / rejected (approval), cancelled (any). */
    private function acceptsOutcome(Instance $instance, Step $step, string $outcome): bool
    {
        if ($outcome === 'cancelled' || $step->type === 'action') {
            return true;
        }
        $node = $this->definition($instance)?->node($step->node) ?? [];

        return in_array($outcome, ($node['kind'] ?? 'task') === 'approval' ? ['approved', 'returned', 'rejected'] : ['done'], true);
    }

    private function idOf(Instance|string $instance): string
    {
        return $instance instanceof Instance ? $instance->id : $instance;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }

    private function later(int $minutes): \DateTimeImmutable
    {
        return $this->now()->modify('+' . $minutes . ' minutes');
    }

    private function report(Throwable $e): void
    {
        $this->logger?->error('flow-designer: ' . $e->getMessage(), ['exception' => $e]);
    }
}
