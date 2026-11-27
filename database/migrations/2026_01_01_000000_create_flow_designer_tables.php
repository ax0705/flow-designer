<?php

declare(strict_types=1);

use FlowDesigner\Storage\SchemaInstaller;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Flow Designer tables (prefix from config flow-designer.table_prefix). Same SQL as `php artisan flow:install`.
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('flow-designer.connection');
    }

    public function up(): void
    {
        (new SchemaInstaller(DB::connection($this->getConnection())->getPdo(), (string) config('flow-designer.table_prefix', 'flow_')))->install();
    }

    public function down(): void
    {
        (new SchemaInstaller(DB::connection($this->getConnection())->getPdo(), (string) config('flow-designer.table_prefix', 'flow_')))->uninstall();
    }
};
