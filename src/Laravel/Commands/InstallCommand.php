<?php

declare(strict_types=1);

namespace FlowDesigner\Laravel\Commands;

use FlowDesigner\Storage\SchemaInstaller;
use Illuminate\Console\Command;

/** Create the flow tables without migrations, or print their SQL (--sql) to run it yourself. */
final class InstallCommand extends Command
{
    protected $signature = 'flow:install {--sql : Only print the SQL}';

    protected $description = 'Flow Designer: create the flow tables (or print the SQL)';

    public function handle(): int
    {
        $connection = $this->laravel['db']->connection(config('flow-designer.connection'));
        $prefix = (string) config('flow-designer.table_prefix', 'flow_');
        if ($this->option('sql')) {
            $this->line(implode(";\n\n", SchemaInstaller::statements($connection->getDriverName(), $prefix)) . ';');

            return self::SUCCESS;
        }
        (new SchemaInstaller($connection->getPdo(), $prefix))->install();
        $this->info('Flow tables are ready (' . $prefix . '*).');

        return self::SUCCESS;
    }
}
