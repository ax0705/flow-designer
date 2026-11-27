<?php

// Flow Designer settings for Laravel (php artisan vendor:publish --tag=flow-designer-config).
// Your own classes (Directory, TaskGateway, Notifier, actions, events, selectors) are bound in a service provider of your app —
// see docs/en/laravel.md.
return [
    // Database connection (null — the default one) and table prefix of the flow tables.
    'connection' => env('FLOW_DESIGNER_CONNECTION'),
    'table_prefix' => env('FLOW_DESIGNER_TABLE_PREFIX', 'flow_'),

    // Run the package migration (creates the flow tables). Turn off if you create the tables yourself.
    'migrations' => true,

    // Languages of schema texts (the first is the default) and the language of texts the engine writes.
    'locales' => ['en', 'uk'],
    'locale' => null, // null — app()->getLocale()

    // Prefix of task keys (your task list recognises the engine's tasks by it).
    'task_key_prefix' => 'flow',

    // Whom to give a task when its "who" finds nobody, e.g. ['role' => 'admin']; [] — the process fails with "no_assignee".
    'default_assignee' => [],

    'timezone' => null, // null — config('app.timezone')
    'date_format' => 'd.m H:i',

    // Use the bundled task table (flow_tasks) as the TaskGateway. Set false when you bind your own TaskGateway.
    'task_table' => true,

    // Locks: 'cache' (Laravel cache locks — needs a store that supports them), 'mysql' (GET_LOCK) or 'none' (one worker only).
    'locks' => 'cache',

    // Limits
    'max_assignees' => 20,
    'max_nodes' => 80,
    'max_edges' => 200,
    'max_subprocess_depth' => 3,
    'max_subprocesses_per_call' => 100,

    // Schedule `flow:tick` every minute automatically (timers, time limits, retries, reminders).
    'schedule' => true,
];
