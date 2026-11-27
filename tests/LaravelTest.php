<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use FlowDesigner\Catalog;
use FlowDesigner\Contracts\Directory;
use FlowDesigner\Designer\Definitions;
use FlowDesigner\Engine;
use FlowDesigner\Laravel\FlowDesignerServiceProvider;
use FlowDesigner\Model\Instance;
use FlowDesigner\Tasks\PdoTaskGateway;
use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;

final class LaravelTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [FlowDesignerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
        $app->singleton(Directory::class, static fn () => new RoleDirectory(['sales' => ['7']]));
        $app->afterResolving(Catalog::class, static fn (Catalog $c) => $c->event('deal.won', 'Deal won')->selector('role', 'Role', [['value' => 'sales', 'label' => 'Sales']]));
    }

    public function test_migration_designer_engine_and_tick_command(): void
    {
        Artisan::call('migrate');
        $this->assertTrue($this->app['db']->getSchemaBuilder()->hasTable('flow_instances'));

        $definitions = $this->app->make(Definitions::class);
        $draft = $definitions->create('acme', 'Welcome');
        $graph = $draft->graph;
        $graph['nodes']['task_1']['assignee'] = ['role' => 'sales'];
        $definitions->save('acme', $draft->key, ['revision' => $draft->revision, 'graph' => $graph, 'trigger' => ['event' => 'deal.won']]);
        $this->assertSame(200, $definitions->publish('acme', $draft->key)['status']);

        $engine = $this->app->make(Engine::class);
        $this->assertSame(1, $engine->event('acme', 'deal.won', ['type' => 'deal', 'ref' => '15', 'label' => 'Deal 15'])['started']);
        $tasks = $this->app->make(PdoTaskGateway::class);
        $open = $tasks->openFor('acme', '7');
        $this->assertCount(1, $open);
        $engine->taskFinished($tasks->finish('acme', $open[0]['id'], 'done', '7'));
        $this->assertSame(Instance::COMPLETED, $this->app->make(\FlowDesigner\Contracts\Store::class)->instances('acme')[0]->status);

        $this->assertSame(0, Artisan::call('flow:tick'));
        $this->assertSame(0, Artisan::call('flow:install', ['--sql' => true]));
        $this->assertStringContainsString('flow_tasks', Artisan::output());
    }
}
