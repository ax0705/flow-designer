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
use FlowDesigner\Storage\PdoStore;
use FlowDesigner\Storage\SchemaInstaller;
use FlowDesigner\Support\FrozenClock;
use FlowDesigner\Support\TaskFinished;
use PHPUnit\Framework\TestCase;

abstract class EngineTestCase extends TestCase
{
    /** MemoryStore, or PdoStore on a real database when FLOW_TEST_DSN is set (see PdoStoreTest). */
    protected MemoryStore|PdoStore $store;

    private ?\PDO $pdo = null;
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
        $dsn = (string) getenv('FLOW_TEST_DSN');
        if ($dsn === '') {
            $this->store = new MemoryStore();
        } else {
            $this->pdo = new \PDO($dsn, (string) getenv('FLOW_TEST_USER'), (string) getenv('FLOW_TEST_PASSWORD'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $this->dropTables();
            (new SchemaInstaller($this->pdo, 'et_'))->install();
            $this->store = new PdoStore($this->pdo, 'et_');
        }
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

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            $this->dropTables();
        }
    }

    private function dropTables(): void
    {
        foreach (['definitions', 'instances', 'steps', 'log', 'inbox', 'tasks'] as $table) {
            $this->pdo?->exec('DROP TABLE IF EXISTS et_' . $table);
        }
    }

    /** @return list<Instance> All instances of a tenant. */
    protected function instancesOf(string $tenant = 't1'): array
    {
        return $this->store instanceof PdoStore ? $this->store->instances($tenant, [], 1000) : array_values(array_filter($this->store->instances(), static fn (Instance $i) => $i->tenant === $tenant));
    }

    /** @return list<array{from: string, to: string}> A chain of steps. */
    protected function line(string ...$nodes): array
    {
        $edges = [];
        for ($i = 0; $i < count($nodes) - 1; $i++) {
            $edges[] = ['from' => $nodes[$i], 'to' => $nodes[$i + 1]];
        }

        return $edges;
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
