<?php

declare(strict_types=1);

namespace FlowDesigner;

use FlowDesigner\Actions\ActionRegistry;

/**
 * What your application offers to processes. The schema validator and the designer use it.
 *
 *   $catalog = (new Catalog($actions))
 *       ->event('deal.won', ['en' => 'Deal won', 'uk' => 'Угоду виграно'])
 *       ->selector('role', ['en' => 'Role'], [['value' => 'sales', 'label' => 'Sales']])     // who: one of the options
 *       ->selector('team', ['en' => 'Team'], $teams, queue: true)                         // one task for the whole team
 *       ->flag('owner', ['en' => 'Account owner'])                                         // who: yes/no
 *       ->channel('inbox', ['en' => 'In-app'])->channel('email', ['en' => 'Email']);
 *
 * Labels are plain strings or texts by locale.
 */
final class Catalog
{
    /** @var array<string, array{label: string|array<string, string>, subject?: string}> */
    private array $events = [];

    /** @var array<string, array{type: string, label: string|array<string, string>, short: string|array<string, string>|null, options: list<array{value: string, label: string|array<string, string>}>, queue: bool}> */
    private array $selectors = [];

    /** @var array<string, string|array<string, string>> */
    private array $channels = [];

    /** @var array<string, string|array<string, string>> */
    private array $outcomes = [];

    /** @var list<string> */
    private array $paths = ['subject', 'data.label', 'data.note', 'last.outcome', 'vars.actor_name'];

    /** @var (\Closure(string $tenant): list<array{key: string, label: string, results?: list<string>}>)|null */
    private ?\Closure $processes = null;

    private bool $anyEvent = false;

    public function __construct(private readonly ActionRegistry $actions = new ActionRegistry())
    {
    }

    public function actions(): ActionRegistry
    {
        return $this->actions;
    }

    // ---------------------------------------------------------------- events

    /** An event of your application a process can start on, wait for, or close a task on. */
    public function event(string $key, string|array $label, ?string $subject = null): self
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $key)) {
            throw new \InvalidArgumentException('Event key: lowercase letters, digits, dot, dash, underscore (3–80): ' . $key);
        }
        $this->events[$key] = ['label' => $label] + ($subject !== null ? ['subject' => $subject] : []);

        return $this;
    }

    /** Accept events that are not declared (only their format is checked). Off by default. */
    public function allowAnyEvent(bool $allow = true): self
    {
        $this->anyEvent = $allow;

        return $this;
    }

    public function allowsAnyEvent(): bool
    {
        return $this->anyEvent;
    }

    public function knowsEvent(string $event): bool
    {
        return isset($this->events[$event]) || ($this->anyEvent && (bool) preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $event));
    }

    /** @return array<string, array{label: string|array<string, string>, subject?: string}> */
    public function events(): array
    {
        return $this->events;
    }

    // ---------------------------------------------------------------- who

    /**
     * A "who" selector with options: role, position, team, department… The value saved in the schema is the option value.
     *
     * @param list<array{value: string, label: string|array<string, string>}> $options
     * @param bool $queue One task for the whole group (anyone in it takes it) instead of a copy per person
     */
    public function selector(string $key, string|array $label, array $options = [], bool $queue = false, string|array|null $short = null): self
    {
        $this->assertSelectorKey($key);
        $this->selectors[$key] = ['type' => 'select', 'label' => $label, 'short' => $short, 'options' => array_values($options), 'queue' => $queue];

        return $this;
    }

    /** A yes/no "who" option: "the account owner", "all administrators"… */
    public function flag(string $key, string|array $label, string|array|null $short = null): self
    {
        $this->assertSelectorKey($key);
        $this->selectors[$key] = ['type' => 'flag', 'label' => $label, 'short' => $short, 'options' => [], 'queue' => false];

        return $this;
    }

    /** @return array<string, array{type: string, label: string|array<string, string>, short: string|array<string, string>|null, options: list<array{value: string, label: string|array<string, string>}>, queue: bool}> */
    public function selectors(): array
    {
        return $this->selectors;
    }

    // ---------------------------------------------------------------- notifications, outcomes, data paths, subprocesses

    public function channel(string $key, string|array $label): self
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key)) {
            throw new \InvalidArgumentException('Channel key: ' . $key);
        }
        $this->channels[$key] = $label;

        return $this;
    }

    /** @return array<string, string|array<string, string>> */
    public function channels(): array
    {
        return $this->channels === [] ? ['inbox' => 'flow::designer.channels.inbox'] : $this->channels;
    }

    /** Label of an outcome of your events or tasks (built-in outcomes already have labels). */
    public function outcome(string $key, string|array $label): self
    {
        $this->outcomes[$key] = $label;

        return $this;
    }

    /** @return array<string, string|array<string, string>> */
    public function outcomes(): array
    {
        return $this->outcomes;
    }

    /** Data fields suggested in conditions (data.amount, data.status…). @param list<string> $paths */
    public function paths(array $paths): self
    {
        $this->paths = array_values(array_unique(array_filter($paths, static fn ($p) => is_string($p) && preg_match(Conditions::PATH, $p))));

        return $this;
    }

    /** @return list<string> */
    public function conditionPaths(): array
    {
        return $this->paths;
    }

    /**
     * Processes a "subprocess" step may start: fn(string $tenant) => [['key' => …, 'label' => …, 'results' => ['done', …]]].
     *
     * @param \Closure(string $tenant): list<array{key: string, label: string, results?: list<string>}> $provider
     */
    public function subprocesses(\Closure $provider): self
    {
        $this->processes = $provider;

        return $this;
    }

    /** @return list<array{key: string, label: string, results: list<string>}> */
    public function processesFor(string $tenant): array
    {
        if ($this->processes === null) {
            return [];
        }

        return array_values(array_map(static fn (array $p) => ['key' => (string) $p['key'], 'label' => (string) ($p['label'] ?? $p['key']),
            'results' => array_values((array) ($p['results'] ?? ['done']))], ($this->processes)($tenant)));
    }

    private function assertSelectorKey(string $key): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) || in_array($key, ['actor', 'subject', 'users'], true)) {
            throw new \InvalidArgumentException('Selector key must be lowercase and not actor/subject/users: ' . $key);
        }
    }
}
