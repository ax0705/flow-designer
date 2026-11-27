<?php

declare(strict_types=1);

namespace FlowDesigner\Laravel\Commands;

use FlowDesigner\Contracts\Store;
use FlowDesigner\Storage\PdoStore;
use Illuminate\Console\Command;

/** Forget delivered event ids older than N days (they only protect against the same event delivered twice). */
final class PruneCommand extends Command
{
    protected $signature = 'flow:prune {--days=30}';

    protected $description = 'Flow Designer: forget old event ids';

    public function handle(Store $store): int
    {
        if ($store instanceof PdoStore) {
            $this->line('Removed: ' . $store->pruneInbox(max(1, (int) $this->option('days'))));
        }

        return self::SUCCESS;
    }
}
