<?php

declare(strict_types=1);

namespace FlowDesigner\Laravel\Commands;

use FlowDesigner\Engine;
use Illuminate\Console\Command;

/** Every minute: timers, time limits of waits, action retries, reminders. Scheduled automatically (config flow-designer.schedule). */
final class TickCommand extends Command
{
    protected $signature = 'flow:tick {--limit=500 : Steps to wake per run}';

    protected $description = 'Flow Designer: wake timers, time limits, retries and reminders that are due';

    public function handle(Engine $engine): int
    {
        $result = $engine->tick(max(1, (int) $this->option('limit')));
        if ($this->getOutput()->isVerbose()) {
            $this->line(sprintf('woken: %d, escalated: %d', $result['woken'], $result['escalated']));
        }

        return self::SUCCESS;
    }
}
