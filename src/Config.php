<?php

declare(strict_types=1);

namespace FlowDesigner;

use FlowDesigner\Model\Instance;

/**
 * Engine and schema settings. All have sensible defaults:
 *
 *   $config = new Config(locales: ['en', 'uk'], locale: 'en', defaultAssignee: ['owner' => true]);
 */
final class Config
{
    /**
     * @param list<string> $locales Languages the texts of a schema may be written in (first — the default)
     * @param string $locale Language of texts the engine writes itself (task titles of failed actions etc.)
     * @param string $taskKeyPrefix Prefix of task keys and of idempotency keys of system actions
     * @param array<string, mixed> $defaultAssignee Whom to give a task when its "who" finds nobody (e.g. ['owner' => true]); [] — nobody
     * @param (\Closure(string $text, string $locale): ?string)|null $textResolver Translate your own text keys found in schemas
     *        (e.g. 'app::hiring.title'); return null for a plain text
     * @param (\Closure(Instance $instance): ?string)|null $runUrl Link to the page of a running process (used in tasks and reminders)
     * @param string $timezone Time zone of dates written for people (RunMap)
     * @param int $maxSubprocessesPerCall How many subprocesses one call of the engine (start, event, decision, timer) may launch in total —
     *        protects from a schema that fans out into thousands of processes
     */
    public function __construct(
        public array $locales = ['en', 'uk'],
        public string $locale = 'en',
        public string $taskKeyPrefix = 'flow',
        public array $defaultAssignee = [],
        public int $maxAssignees = 20,
        public int $maxStepsPerRun = 200,
        public int $maxSubprocessDepth = 3,
        public int $maxPending = 200,
        public int $maxNodes = 80,
        public int $maxEdges = 200,
        public ?\Closure $textResolver = null,
        public ?\Closure $runUrl = null,
        public string $timezone = 'UTC',
        public string $dateFormat = 'd.m H:i',
        public int $maxSubprocessesPerCall = 100,
    ) {
        $this->locales = array_values(array_unique(array_filter(array_map('strval', $locales)))) ?: ['en'];
    }

    public function fallbackLocale(): string
    {
        return in_array('en', $this->locales, true) ? 'en' : $this->locales[0];
    }
}
