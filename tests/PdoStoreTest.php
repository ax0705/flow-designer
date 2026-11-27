<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Designer\DesignerConfig;
use FlowDesigner\Designer\Definitions;
use FlowDesigner\Engine;
use FlowDesigner\Model\Instance;
use FlowDesigner\Run\RunMap;
use FlowDesigner\Schema;
use FlowDesigner\Storage\PdoStore;
use FlowDesigner\Storage\SchemaInstaller;
use FlowDesigner\Support\FrozenClock;
use FlowDesigner\Support\Labels;
use FlowDesigner\Support\Translator;
use FlowDesigner\Tasks\PdoTaskGateway;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs on SQLite in memory; on MySQL / MariaDB or PostgreSQL when FLOW_TEST_DSN is set
 * (FLOW_TEST_DSN="pgsql:host=127.0.0.1;port=5432;dbname=flow" FLOW_TEST_USER=… FLOW_TEST_PASSWORD=…) — tables wf_* are dropped before and after.
 */
final class PdoStoreTest extends TestCase
{
    private PDO $pdo;
    private PdoStore $store;
    private PdoTaskGateway $tasks;
    private Catalog $catalog;
    private Config $config;
    private Schema $schema;
    private Definitions $definitions;
    private Engine $engine;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        $dsn = (string) getenv('FLOW_TEST_DSN');
        if ($dsn === '') {
            if (!extension_loaded('pdo_sqlite')) {
                $this->markTestSkipped('pdo_sqlite is not installed');
            }
            $this->pdo = new PDO('sqlite::memory:');
        } else {
            $this->pdo = new PDO($dsn, (string) getenv('FLOW_TEST_USER'), (string) getenv('FLOW_TEST_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->dropTables();
        }
        (new SchemaInstaller($this->pdo, 'wf_'))->install();
        (new SchemaInstaller($this->pdo, 'wf_'))->install(); // twice is fine
        $this->store = new PdoStore($this->pdo, 'wf_');
        $this->tasks = new PdoTaskGateway($this->pdo, 'wf_');
        $this->catalog = (new Catalog())->event('deal.won', 'Deal won')->selector('role', 'Role', [['value' => 'sales', 'label' => 'Sales']]);
        $this->config = new Config(locales: ['en', 'uk'], locale: 'uk', timezone: 'Europe/Kyiv');
        $this->schema = new Schema($this->catalog, $this->config);
        $this->definitions = new Definitions($this->store, $this->schema);
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-03-02 08:00:00', new \DateTimeZone('UTC')));
        $this->engine = new Engine($this->store, $this->config, $this->catalog, new RoleDirectory(['sales' => ['u1']]), $this->tasks, clock: $this->clock);
    }

    protected function tearDown(): void
    {
        if ((string) getenv('FLOW_TEST_DSN') !== '' && isset($this->pdo)) {
            $this->dropTables();
        }
    }

    private function dropTables(): void
    {
        foreach (['definitions', 'instances', 'steps', 'log', 'inbox', 'tasks'] as $table) {
            $this->pdo->exec('DROP TABLE IF EXISTS wf_' . $table);
        }
    }

    public function test_installer_sql_for_every_driver(): void
    {
        foreach (['mysql', 'pgsql', 'sqlite'] as $driver) {
            $sql = implode(";\n", SchemaInstaller::statements($driver, 'flow_'));
            $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS flow_instances', $sql);
            $this->assertStringContainsString('flow_tasks', $sql);
        }
        $this->assertStringContainsString('ENGINE=InnoDB', SchemaInstaller::statements('mysql')[0]);
    }

    public function test_designer_draft_save_conflict_and_publish(): void
    {
        $draft = $this->definitions->create('acme', 'Hiring', 'u9', 'Olena');
        $this->assertSame(1, $draft->revision);
        $this->assertSame('Початок', $draft->graph['nodes']['start']['name']['uk']);

        $graph = $draft->graph;
        $graph['nodes']['task_1']['assignee'] = ['role' => 'sales'];
        $saved = $this->definitions->save('acme', $draft->key, ['revision' => 1, 'graph' => $graph, 'name' => ['uk' => 'Найм', 'xx' => 'bad']], 'u9', 'Olena');
        $this->assertSame(200, $saved['status']);
        $this->assertSame(2, $saved['revision']);
        $this->assertSame([], $saved['errors']);

        $conflict = $this->definitions->save('acme', $draft->key, ['revision' => 1, 'graph' => $graph], 'u8', 'Ivan');
        $this->assertSame(409, $conflict['status']);
        $this->assertStringContainsString('Olena', $conflict['message']);

        $published = $this->definitions->publish('acme', $draft->key, 'u9', 'Olena');
        $this->assertSame(200, $published['status']);
        $this->assertSame(1, $published['version']);
        $this->assertNull($this->store->draft('acme', $draft->key));
        $this->assertSame(['uk' => 'Найм'], $this->store->findDefinition('acme', $draft->key)->name);

        // second version
        $again = $this->definitions->openDraft('acme', $draft->key, 'u9', 'Olena');
        $this->assertNotNull($again);
        $this->assertSame(2, $this->definitions->publish('acme', $draft->key)['version']);
        $this->assertCount(1, $this->store->definitions('acme'));
    }

    public function test_publish_is_refused_with_errors(): void
    {
        $draft = $this->definitions->create('acme', 'Broken');
        $graph = $draft->graph;
        unset($graph['nodes']['end']);
        $this->definitions->save('acme', $draft->key, ['revision' => 1, 'graph' => $graph]);
        $reply = $this->definitions->publish('acme', $draft->key);
        $this->assertSame(422, $reply['status']);
        $this->assertContains('no_end', array_column($reply['errors'], 'code'));
    }

    public function test_full_run_through_sql_with_task_table_and_run_map(): void
    {
        $draft = $this->definitions->create('acme', 'Approve deal');
        $graph = [
            'nodes' => [
                'start' => ['type' => 'start', 'name' => 'Start'],
                'ok' => ['type' => 'task', 'kind' => 'approval', 'name' => 'Approval', 'title' => 'Approve {subject}', 'assignee' => ['role' => 'sales']],
                'wait' => ['type' => 'timer', 'name' => 'Pause', 'hours' => 1],
                'end' => ['type' => 'end', 'name' => 'Done', 'result' => 'approved'],
                'no' => ['type' => 'end', 'name' => 'No', 'result' => 'rejected'],
            ],
            'edges' => [['from' => 'start', 'to' => 'ok'], ['from' => 'ok', 'to' => 'wait', 'on' => 'approved'], ['from' => 'ok', 'to' => 'no'], ['from' => 'wait', 'to' => 'end']],
        ];
        $this->definitions->save('acme', $draft->key, ['revision' => 1, 'graph' => $graph, 'trigger' => ['event' => 'deal.won']]);
        $this->definitions->publish('acme', $draft->key);

        $this->assertSame(1, $this->engine->event('acme', 'deal.won', ['type' => 'deal', 'ref' => 'D-7', 'label' => 'Deal 7'], eventId: 'evt-1')['started']);
        $this->assertTrue($this->engine->event('acme', 'deal.won', ['type' => 'deal', 'ref' => 'D-7'], eventId: 'evt-1')['duplicate']);

        $open = $this->tasks->openFor('acme', 'u1');
        $this->assertCount(1, $open);
        $this->assertSame('Approve Deal 7', $open[0]['title']);
        $this->assertSame('approval', $open[0]['kind']);
        $this->assertNull($this->tasks->finish('acme', $open[0]['id'], 'approved', 'someone-else'), 'not their task');
        $this->assertNull($this->tasks->finish('acme', $open[0]['id'], 'done', 'u1'), 'wrong outcome for an approval');
        $finished = $this->tasks->finish('acme', $open[0]['id'], 'approved', 'u1', 'Ulyana');
        $this->assertNotNull($finished);
        $this->assertTrue($this->engine->taskFinished($finished));
        $this->assertSame([], $this->tasks->openFor('acme', 'u1'));

        $instance = $this->store->instances('acme')[0];
        $map = (new RunMap($this->store, new Labels($this->catalog, $this->config, new Translator())))->build($instance);
        $this->assertSame('done', $map['nodes']['ok']['state']);
        $this->assertSame('active', $map['nodes']['wait']['state']);
        $this->assertSame('todo', $map['nodes']['end']['state']);
        $this->assertStringContainsString('погоджено', $map['nodes']['ok']['line']);
        $this->assertContains(1, $map['traversed']);
        $this->assertNotContains(2, $map['traversed']);
        $this->assertSame('Процес запущено', $map['log'][0]['line']);

        $this->clock->travel('+61 minutes');
        $this->engine->tick();
        $done = $this->store->findInstance($instance->id);
        $this->assertSame(Instance::COMPLETED, $done->status);
        $this->assertSame('approved', $done->result);

        $config = (new DesignerConfig($this->catalog, $this->config))->designer($this->definitions->openDraft('acme', $draft->key), 'acme', 'uk', ['save' => '/s']);
        $this->assertSame('Задача', $config['t']['types']['task']);
        $this->assertSame('role', $config['catalog']['selectors'][0]['key']);
        $this->assertSame(['save' => '/s'], $config['urls']);

        // The run view gets only what drawing needs: no "who", task texts or other step settings.
        $designer = new DesignerConfig($this->catalog, $this->config);
        $run = $designer->run($done, new RunMap($this->store, $designer->labels()), 'uk');
        $nodes = json_decode((string) json_encode($run['graph']['nodes']), true);
        $this->assertSame('done', $run['map']['nodes']['ok']['state']);
        foreach ($nodes as $node) {
            $this->assertSame([], array_diff(array_keys($node), ['type', 'kind', 'name', 'ui']));
            $this->assertIsString($node['name']);
        }
    }
}
