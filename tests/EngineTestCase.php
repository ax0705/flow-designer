<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use FlowDesigner\Actions\ActionRegistry;
use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Engine;
use FlowDesigner\Model\Definition;
use FlowDesigner\Model\Instance;
use FlowDesigner\Schema;
use FlowDesigner\Storage\MemoryStore;
use FlowDesigner\Support\FrozenClock;
use FlowDesigner\Support\TaskFinished;
use PHPUnit\Framework\TestCase;

abstract class EngineTestCase extends TestCase
{
    protected MemoryStore $store;
    protected RecordingTasks $tasks;
    protected RecordingNotifier $notifier;
    protected FrozenClock $clock;
    protected Catalog $catalog;
    protected Config $config;
    protected Schema $schema;
    protected PingAction $ping;
    protected Engine $engine;

    protected function setUp(): void
    {
        $this->store = new MemoryStore();
        $this->tasks = new RecordingTasks();
        $this->notifier = new RecordingNotifier();
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-01-05 09:00:00', new \DateTimeZone('UTC')));
        $this->ping = new PingAction();
        $actions = new ActionRegistry();
        $actions->register($this->ping);
        $this->catalog = (new Catalog($actions))
            ->event('deal.won', ['en' => 'Deal won', 'uk' => 'Угоду виграно'])
            ->event('deal.lost', 'Deal lost')
            ->event('doc.signed', 'Document signed')
            ->selector('role', 'Role', [['value' => 'sales', 'label' => 'Sales'], ['value' => 'boss', 'label' => 'Boss']])
            ->selector('team', 'Team', [['value' => 'support', 'label' => 'Support']], queue: true)
            ->channel('inbox', 'In-app')->channel('email', 'Email');
        $this->config = new Config(locales: ['en', 'uk'], locale: 'en');
        $this->schema = new Schema($this->catalog, $this->config);
        $this->engine = new Engine($this->store, $this->config, $this->catalog, new RoleDirectory(['sales' => ['u1', 'u2'], 'boss' => ['b1']]),
            $this->tasks, $this->notifier, clock: $this->clock);
    }

    /** @param array<string, mixed> $graph @param array<string, mixed> $trigger */
    protected function define(string $key, array $graph, array $trigger = ['event' => 'manual'], ?string $tenant = 't1'): Definition
    {
        return $this->store->addDefinition(new Definition(null, $tenant, $key, 1, ucfirst($key), null, $this->schema->trigger($trigger), $this->schema->normalize($graph)));
    }

    protected function startSimple(Definition $definition, array $data = [], string $actor = 'starter'): Instance
    {
        return $this->engine->start($definition, 't1', ['type' => 'deal', 'ref' => 'd1', 'label' => 'Deal #1', 'user' => 'owner1'], $data, $actor, 'Starter');
    }

    protected function finish(string $user, string $outcome = 'done', ?string $name = null): bool
    {
        $mine = $this->tasks->for($user);
        $this->assertNotEmpty($mine, "User $user has no open task");

        return $this->engine->taskFinished(new TaskFinished('t1', $mine[0]->key, $outcome, $user, $name ?? $user));
    }

    protected function fresh(Instance $instance): Instance
    {
        return $this->store->findInstance($instance->id);
    }

    /** @return list<string> */
    protected function activeNodes(Instance $instance): array
    {
        return array_values(array_map(static fn ($s) => $s->node, array_filter($this->store->steps($instance->id), static fn ($s) => $s->isActive())));
    }
}
