<?php

declare(strict_types=1);

namespace FlowDesigner\Laravel;

use FlowDesigner\Actions\ActionRegistry;
use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Contracts\Clock;
use FlowDesigner\Contracts\DefinitionStore;
use FlowDesigner\Contracts\Directory;
use FlowDesigner\Contracts\Locker;
use FlowDesigner\Contracts\Notifier;
use FlowDesigner\Contracts\Store;
use FlowDesigner\Contracts\TaskGateway;
use FlowDesigner\Designer\Definitions;
use FlowDesigner\Designer\Describe;
use FlowDesigner\Designer\DesignerConfig;
use FlowDesigner\Engine;
use FlowDesigner\Laravel\Commands\InstallCommand;
use FlowDesigner\Laravel\Commands\PruneCommand;
use FlowDesigner\Laravel\Commands\TickCommand;
use FlowDesigner\Locks\MysqlLocker;
use FlowDesigner\Locks\NullLocker;
use FlowDesigner\Run\RunMap;
use FlowDesigner\Schema;
use FlowDesigner\Storage\PdoStore;
use FlowDesigner\Support\Labels;
use FlowDesigner\Support\NullDirectory;
use FlowDesigner\Support\NullNotifier;
use FlowDesigner\Support\NullTaskGateway;
use FlowDesigner\Support\SystemClock;
use FlowDesigner\Support\Translator;
use FlowDesigner\Tasks\PdoTaskGateway;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Laravel integration (auto-discovered). Everything is a singleton you can resolve or replace:
 *
 *   app(Engine::class)->event($tenant, 'deal.won', ['type' => 'deal', 'ref' => $deal->id, 'label' => $deal->title]);
 *
 * In a service provider of your app:
 *
 *   $this->app->singleton(Directory::class, MyDirectory::class);            // who is "role: sales"
 *   $this->app->callAfterResolving(Catalog::class, fn (Catalog $c) => $c->event('deal.won', 'Deal won')->selector(...));
 *   $this->app->callAfterResolving(ActionRegistry::class, fn (ActionRegistry $a) => $a->register(new SendInvoice()));
 */
final class FlowDesignerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/flow-designer.php', 'flow-designer');

        $this->app->singleton(Config::class, static function (Application $app): Config {
            $c = (array) $app['config']->get('flow-designer');

            return new Config(
                locales: (array) ($c['locales'] ?? ['en']),
                locale: (string) ($c['locale'] ?? $app->getLocale()),
                taskKeyPrefix: (string) ($c['task_key_prefix'] ?? 'flow'),
                defaultAssignee: (array) ($c['default_assignee'] ?? []),
                maxAssignees: (int) ($c['max_assignees'] ?? 20),
                maxSubprocessDepth: (int) ($c['max_subprocess_depth'] ?? 3),
                maxNodes: (int) ($c['max_nodes'] ?? 80),
                maxEdges: (int) ($c['max_edges'] ?? 200),
                timezone: (string) ($c['timezone'] ?? $app['config']->get('app.timezone', 'UTC')),
                dateFormat: (string) ($c['date_format'] ?? 'd.m H:i'),
                maxSubprocessesPerCall: (int) ($c['max_subprocesses_per_call'] ?? 100),
            );
        });
        $this->app->singleton(Translator::class, static function (Application $app): Translator {
            $translator = new Translator((string) $app['config']->get('app.fallback_locale', 'en'));
            // Your translations (php artisan vendor:publish --tag=flow-designer-lang) override the bundled ones.
            foreach (glob($app->langPath('vendor/flow-designer') . '/*.php') ?: [] as $file) {
                $translator->extend(basename($file, '.php'), (array) require $file);
            }

            return $translator;
        });
        $this->app->singleton(ActionRegistry::class, static fn (Application $app) => new ActionRegistry($app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null));
        $this->app->singleton(Catalog::class, static fn (Application $app) => new Catalog($app->make(ActionRegistry::class)));
        $this->app->singleton(Schema::class, static fn (Application $app) => new Schema($app->make(Catalog::class), $app->make(Config::class)));

        $this->app->singleton(PdoStore::class, static fn (Application $app) => new PdoStore(
            $app['db']->connection($app['config']->get('flow-designer.connection'))->getPdo(),
            (string) $app['config']->get('flow-designer.table_prefix', 'flow_'),
        ));
        $this->app->singletonIf(Store::class, PdoStore::class);
        $this->app->singletonIf(DefinitionStore::class, PdoStore::class);

        $this->app->singleton(PdoTaskGateway::class, static fn (Application $app) => new PdoTaskGateway(
            $app['db']->connection($app['config']->get('flow-designer.connection'))->getPdo(),
            (string) $app['config']->get('flow-designer.table_prefix', 'flow_'),
        ));
        $this->app->singletonIf(TaskGateway::class, static fn (Application $app) => $app['config']->get('flow-designer.task_table', true)
            ? $app->make(PdoTaskGateway::class) : new NullTaskGateway());
        $this->app->singletonIf(Directory::class, NullDirectory::class);
        $this->app->singletonIf(Notifier::class, NullNotifier::class);
        $this->app->singletonIf(Clock::class, SystemClock::class);
        $this->app->singletonIf(Locker::class, static fn (Application $app) => match ($app['config']->get('flow-designer.locks', 'cache')) {
            'mysql' => new MysqlLocker($app['db']->connection($app['config']->get('flow-designer.connection'))->getPdo()),
            'none' => new NullLocker(),
            default => new CacheLocker($app['cache']->store()),
        });

        $this->app->singleton(Engine::class, static fn (Application $app) => new Engine(
            store: $app->make(Store::class), config: $app->make(Config::class), catalog: $app->make(Catalog::class),
            directory: $app->make(Directory::class), tasks: $app->make(TaskGateway::class), notifier: $app->make(Notifier::class),
            locker: $app->make(Locker::class), clock: $app->make(Clock::class),
            logger: $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null, translator: $app->make(Translator::class),
        ));
        $this->app->singleton(Definitions::class, static function (Application $app): Definitions {
            $store = $app->make(Store::class);

            return new Definitions($store instanceof DefinitionStore ? $store : $app->make(PdoStore::class), $app->make(Schema::class),
                $app->make(Translator::class), $app->make(Locker::class));
        });
        $this->app->singleton(Labels::class, static fn (Application $app) => new Labels($app->make(Catalog::class), $app->make(Config::class), $app->make(Translator::class)));
        $this->app->singleton(DesignerConfig::class, static fn (Application $app) => new DesignerConfig($app->make(Catalog::class), $app->make(Config::class), $app->make(Translator::class)));
        $this->app->singleton(Describe::class, static fn (Application $app) => new Describe($app->make(Catalog::class), $app->make(Config::class), $app->make(Translator::class)));
        $this->app->singleton(RunMap::class, static fn (Application $app) => new RunMap($app->make(Store::class), $app->make(Labels::class)));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config/flow-designer.php' => config_path('flow-designer.php')], 'flow-designer-config');
            $this->publishes([__DIR__ . '/../../dist' => public_path('vendor/flow-designer')], ['flow-designer-assets', 'laravel-assets']);
            $this->publishes([__DIR__ . '/../../resources/lang' => lang_path('vendor/flow-designer')], 'flow-designer-lang');
            $this->commands([TickCommand::class, InstallCommand::class, PruneCommand::class]);
            if ($this->app['config']->get('flow-designer.migrations', true)) {
                $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
            }
        }

        if ($this->app['config']->get('flow-designer.schedule', true)) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('flow:tick')->everyMinute()->withoutOverlapping()->onOneServer();
                $schedule->command('flow:prune')->daily();
            });
        }
    }
}
