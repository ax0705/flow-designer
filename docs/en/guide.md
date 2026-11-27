# Flow Designer — developer guide

Flow Designer is a business-process (BPM) engine and a visual drag-and-drop designer for PHP 8.1+.
People draw a process in the browser (steps, lines, who does what); the engine runs it: gives tasks to people,
waits for events, checks conditions, pauses, starts subprocesses and calls actions of your system.

It does not depend on a framework. With Laravel it registers itself (service provider, migration, `flow:tick`);
in plain PHP you create a few objects yourself.

Contents

1. [Concepts](#1-concepts)
2. [Install](#2-install)
3. [Quick start (plain PHP)](#3-quick-start-plain-php)
4. [The schema format](#4-the-schema-format)
5. [The engine API](#5-the-engine-api)
6. [Connecting your application](#6-connecting-your-application) — Catalog, Directory, TaskGateway, Notifier, Locker, Store
7. [System actions](#7-system-actions)
8. [The designer in the browser](#8-the-designer-in-the-browser)
9. [Run view and history](#9-run-view-and-history)
10. [Laravel](#10-laravel)
11. [Texts and languages](#11-texts-and-languages)
12. [Multi-tenancy, security, limits](#12-multi-tenancy-security-limits)
13. [Recipes: vTiger CRM and other existing systems](#13-recipes-vtiger-crm-and-other-existing-systems)
14. [Reference](#14-reference)

---

## 1. Concepts

| Word | Meaning |
|---|---|
| **Definition** | A process schema: steps (nodes), lines (edges), the trigger. Versioned: publishing creates version N+1; runs started earlier finish on their own version. |
| **Draft** | The schema being edited in the designer (one per process key). Autosaved, published with one call. |
| **Instance** (run) | One execution of a definition about one **subject** (a deal, a candidate, a ticket…). |
| **Subject** | What the process is about: `type`, `ref` (your id), `label` (for people), `user` (a person it is about, optional). |
| **Step** | A step of a run (one node may be visited several times). |
| **Tenant** | Your organisation / account / company id. Everything is isolated by tenant. Single-tenant apps use any constant, e.g. `'main'`. |
| **Outcome** | The result of a step (`done`, `approved`, `timeout`, `won`…). Lines may say `on: outcome`; a line without `on` is "otherwise". |
| **Catalog** | What your application offers to the designer: events, "who" selectors, notification channels, actions. |

Step types: `start`, `end`, `task` (kind `task` or `approval`), `notify`, `condition`, `parallel`, `join`, `wait`, `timer`,
`subprocess`, `action`.

## 2. Install

```bash
composer require ax0705/flow-designer
```

Requirements: PHP 8.1+, ext-pdo, ext-json, ext-mbstring; a database supported by PDO (MySQL / MariaDB, PostgreSQL, SQLite).
Laravel: 12 or 13 (11 works but no longer gets security fixes). The whole suite runs on every change for PHP 8.1 – 8.5 on MySQL, PostgreSQL and SQLite.

The browser part is already built: `vendor/ax0705/flow-designer/dist/flow-designer.js` and `flow-designer.css`
(React and the diagram library are inside — nothing else to install). Copy both files to a public folder
(Laravel: `php artisan vendor:publish --tag=flow-designer-assets`).

## 3. Quick start (plain PHP)

```php
use FlowDesigner\{Catalog, Config, Engine, Schema};
use FlowDesigner\Designer\{Definitions, DesignerConfig};
use FlowDesigner\Storage\{PdoStore, SchemaInstaller};
use FlowDesigner\Tasks\PdoTaskGateway;
use FlowDesigner\Locks\MysqlLocker;

$pdo = new PDO('mysql:host=127.0.0.1;dbname=app;charset=utf8mb4', $user, $password);
(new SchemaInstaller($pdo, 'flow_'))->install();          // once (safe to repeat)

$catalog = (new Catalog())
    ->event('deal.won', ['en' => 'Deal won', 'uk' => 'Угоду виграно'])
    ->selector('role', 'Role', [['value' => 'sales', 'label' => 'Sales'], ['value' => 'boss', 'label' => 'Boss']]);
$config  = new Config(locales: ['en', 'uk'], locale: 'en');
$store   = new PdoStore($pdo, 'flow_');
$tasks   = new PdoTaskGateway($pdo, 'flow_');               // or your own task list (section 6)
$engine  = new Engine($store, $config, $catalog, new MyDirectory(), $tasks, locker: new MysqlLocker($pdo));
$definitions = new Definitions($store, new Schema($catalog, $config));
```

Something happened in your app — tell the engine:

```php
$engine->event('main', 'deal.won', ['type' => 'deal', 'ref' => (string) $deal->id, 'label' => $deal->title], ['amount' => $deal->amount],
    actorId: (string) $user->id, actorName: $user->name, eventId: 'deal-won-' . $deal->id);
```

A person finished a task:

```php
$finished = $tasks->finish('main', $taskId, 'approved', (string) $user->id, $user->name, $note);
if ($finished) { $engine->taskFinished($finished); }
```

Every minute (cron):

```bash
* * * * * php /path/to/tick.php      # $engine->tick();
```

A complete small application is in [`examples/plain-php`](../../examples/plain-php): process list, designer,
start, my tasks, run view — `php -S 127.0.0.1:8090 -t examples/plain-php`.

## 4. The schema format

A definition graph is plain JSON (the designer writes it; you may also write it in code):

```json
{
  "nodes": {
    "start":  {"type": "start", "name": {"en": "Deal won"}},
    "check":  {"type": "condition", "rules": [{"if": ["data.amount", ">=", "10000"], "then": "big"}], "else": "small"},
    "ok":     {"type": "task", "kind": "approval", "title": "Approve {subject}", "assignee": {"role": "boss"}, "due_hours": 8,
               "escalate": {"after_hours": 8, "to": {"role": "boss"}}},
    "invoice":{"type": "action", "action": "billing.send_invoice", "params": {"amount": "{data.amount}"}, "retries": 3, "retry_minutes": 5},
    "end":    {"type": "end", "result": "done"},
    "no":     {"type": "end", "result": "rejected"}
  },
  "edges": [
    {"from": "start", "to": "check"},
    {"from": "check", "to": "ok", "on": "big"},
    {"from": "check", "to": "invoice", "on": "small"},
    {"from": "ok", "to": "invoice", "on": "approved"},
    {"from": "ok", "to": "no"},
    {"from": "invoice", "to": "end"}
  ]
}
```

Node ids: `^[a-z][a-z0-9_]{0,40}$`. Outcomes: `^[a-z][a-z0-9_]{0,31}$`. Every node may have `name` and `ui: {x, y}` (designer position).
Always pass graphs through `Schema::normalize()` (the designer and `Definitions` do it) — it removes anything unknown or unsafe.

### Texts

Any text is a string or `{locale: text}`. Placeholders: `{subject}`, `{data.field}`, `{vars.actor_name}`, `{last.field}`.
`data` — the data passed at start/event; `vars` — who acted last (`actor`, `actor_name`); `last` — the data of the last
event / action result. Strings starting with `flow::` are library texts; your own keys (e.g. `app::hiring.title`) are translated
by `Config::$textResolver`.

### Node reference

| Type | Fields | Outcomes |
|---|---|---|
| `start` | — | — |
| `end` | `result` (default `done`) — the result of the run | — |
| `task` | `kind` (`task`/`approval`), `title`, `description`, `assignee` (who), `fallback` (who, if nobody found), `priority` 1–4, `due_hours`, `url`, `checklist` [texts], `escalate: {after_hours, to: who}`, `close_on: {event: outcome}` | task: `done`, `cancelled`; approval: `approved`, `returned`, `rejected`, `cancelled`; plus `close_on` outcomes |
| `notify` | `to` (who), `title`, `body`, `channels` [keys], `url` | moves on at once |
| `condition` | `rules: [{if: [path, operator, value], then: outcome}]`, `else` | `then` values and `else` |
| `parallel` | — | all lines start at once |
| `join` | — | waits for all incoming branches |
| `wait` | `events: {event: outcome}`, `timeout_hours` (0 — no limit) | event outcomes, `timeout` |
| `timer` | `days`, `hours` | moves on when the time is up |
| `subprocess` | `process` (key), `wait` (default true) | the `result` of the child's end, `cancelled`, `failed`; `launched` when `wait: false` |
| `action` | `action` (key), `params`, `retries` 0–10, `retry_minutes`, `on_fail` (`task`/`line`), `fallback` (who) | action outcomes, `failed` |

Condition operators: `=`, `!=`, `in`, `not_in`, `>`, `>=`, `<`, `<=`, `empty`, `not_empty`, `contains`. Paths: `data.*`, `vars.*`, `last.*`, `subject`.

### "Who"

```json
{"role": "sales", "owner": true, "actor": true, "subject": true, "users": ["17", "42"]}
```

* `actor` — whoever acted last (started the process, decided the previous task, sent the event);
* `subject` — the `user` of the subject;
* `users` — specific people (your ids as strings);
* any other key — a **selector** you declared in the Catalog; your `Directory` turns it into people or a queue.

If "who" finds nobody, `fallback` is used, then `Config::$defaultAssignee`; if still nobody — the run fails with `no_assignee`.

## 5. The engine API

```php
$engine->start($keyOrDefinition, $tenant, $subject, $data = [], $actorId = null, $actorName = null): Instance
$engine->event($tenant, $event, $subject, $data = [], $actorId = null, $actorName = null, $eventId = null): array
       // ['advanced' => n, 'started' => n, 'duplicate' => bool]
$engine->taskFinished(TaskFinished $finished): bool
$engine->tick(int $limit = 500): array                    // ['woken' => n, 'escalated' => n] — call every minute
$engine->cancel($instance, $actorId, $actorName): bool    // stops the run, cancels its tasks and subprocesses
$engine->pause($instance, …) / $engine->resume($instance, …)
$engine->retryAction($instance, $nodeId, …)               // a failed action — try again now
```

`event()` does two things: moves on runs of this subject waiting for the event (`wait` steps, tasks with `close_on`)
and starts processes whose trigger is this event. Pass `eventId` when the same event may arrive twice (webhooks, queues).

Paused runs keep their tasks open; decisions and events are remembered and applied on `resume()`.

`tick()` wakes timers and time limits, retries actions and sends reminders for overdue tasks. Run it every minute
(Laravel schedules `flow:tick` itself). Several servers: use a shared lock (MysqlLocker / CacheLocker), cron on one server is enough.

## 6. Connecting your application

### Catalog

```php
$catalog = (new Catalog($actions))
    ->event('deal.won', ['en' => 'Deal won'])                               // events a process may start on / wait for
    ->allowAnyEvent()                                                       // optional: accept undeclared events too
    ->selector('role', 'Role', $roles)                                      // who: one of the options → Directory
    ->selector('team', 'Team', $teams, queue: true)                         // one task for the whole group
    ->flag('owner', 'Account owner')                                        // who: yes/no → Directory
    ->channel('inbox', 'In-app')->channel('email', 'Email')                 // notification channels
    ->outcome('won', 'Deal won')                                            // labels of your outcomes
    ->paths(['subject', 'data.amount', 'data.stage'])                       // fields suggested in conditions
    ->subprocesses(fn (string $tenant) => [['key' => 'onboarding', 'label' => 'Onboarding', 'results' => ['done']]]);
```

### Directory — who is "role: sales"

```php
final class MyDirectory implements FlowDesigner\Contracts\Directory
{
    public function resolve(string $tenant, array $selectors, Instance $instance, int $limit): Assignment
    {
        if (isset($selectors['team'])) return Assignment::queue('team:' . $selectors['team']);   // one shared task
        $ids = [];
        if (isset($selectors['role'])) $ids = [...$ids, ...User::idsWithRole($tenant, $selectors['role'], $limit)];
        if (!empty($selectors['owner'])) $ids[] = Deal::ownerId($instance->subjectRef);
        return Assignment::users($ids);
    }
}
```

Only selector keys are passed (`actor`, `subject`, `users` are handled by the engine). A selector that declares options
takes only one of them — a value typed into the schema that is not among the options is dropped.

**Specific people.** "Who → users" holds user ids typed by the designer. In a multi-tenant application implement
`Contracts\UserFilter` on your Directory so the engine keeps only the people of the tenant:

```php
final class MyDirectory implements Directory, UserFilter
{
    public function allowedUsers(string $tenant, array $ids): array
    {
        return User::where('tenant_id', $tenant)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();
    }
    // resolve() as above
}
```

### TaskGateway — where tasks go

Use the bundled `PdoTaskGateway` (table `flow_tasks`) or connect your own task list / CRM activities:

```php
final class CrmTasks implements FlowDesigner\Contracts\TaskGateway
{
    public function open(TaskRequest $t): bool
    {
        // $t->key is unique and stable — store it with the task; creating the same key twice must not duplicate.
        Activity::firstOrCreate(['external_key' => $t->key], [
            'assigned_to' => $t->assignee, 'group' => $t->queue, 'subject' => $t->title, 'description' => $t->description,
            'due' => $t->dueAt, 'priority' => $t->priority, 'is_approval' => $t->isApproval(),
        ]);
        return true;
    }

    public function close(string $tenant, string $key, string $status, ?string $note = null): void
    {
        Activity::where('external_key', $key)->where('status', 'open')->update(['status' => $status, 'note' => $note]);
    }
}
// When a person completes the activity:
$engine->taskFinished(new TaskFinished($tenant, $activity->external_key, 'done', $userId, $userName, $note));
```

Do not call `taskFinished()` for closes the engine made itself (`close()`). The engine accepts only the results a step offers —
`done` for a task, `approved` / `returned` / `rejected` for an approval, `cancelled` for any — so a person cannot choose a line
by sending another result; your gateway should still check that the person is the assignee.

### Notifier

```php
final class MyNotifier implements FlowDesigner\Contracts\Notifier
{
    public function send(Notification $n): bool
    {
        foreach ($n->users as $id) {
            $user = User::where('tenant_id', $n->tenant)->find($id);   // always within the tenant
            if ($user === null) continue;
            Mail::to($user)->send(new FlowMessage($n->title($user->locale), $n->body($user->locale), $n->url));
        }
        return true;
    }
}
```

`$n->type` is `notify` or `escalation`; `$n->channels` — channel keys chosen in the schema.

### Locker

`NullLocker` (one worker), `FileLocker($dir)` (one server), `MysqlLocker($pdo)`, `Laravel\CacheLocker` (shared cache).
All are re-entrant. Use a real locker as soon as web requests and cron may touch the same process. System actions run inside
the lock: keep `CacheLocker`'s lifetime (default 600 s) longer than your slowest action.

### Store

`PdoStore` keeps everything in 5 tables (+ `flow_tasks`). To keep processes in your own tables implement
`Contracts\Store` (and `Contracts\DefinitionStore` for the designer); `MemoryStore` is a short readable example.
`SchemaInstaller::statements($driver, $prefix)` returns the SQL if you prefer migrations of your own.

### Clock, ids

`Contracts\Clock` (tests: `Support\FrozenClock` with `travel('+2 hours')`), `Contracts\IdGenerator` (default: 10 random characters).

## 7. System actions

An action is something your system does by itself as a step: send an invoice, create a ticket, call an API.

```php
final class SendInvoice implements FlowDesigner\Actions\Action
{
    public function key(): string { return 'billing.send_invoice'; }

    public function describe(string $locale): array
    {
        return ['title' => 'Send an invoice', 'description' => 'Creates an invoice and emails it.', 'outcomes' => ['sent' => 'invoice sent']];
    }

    public function params(string $tenant, string $locale): array
    {
        return [
            ['name' => 'amount', 'type' => 'number', 'label' => 'Amount', 'help' => 'Placeholders like {data.amount} work', 'required' => true],
            ['name' => 'template', 'type' => 'select', 'label' => 'Template', 'options' => [['value' => 'short', 'label' => 'Short']]],
        ];
    }

    public function run(ActionContext $c): ActionResult
    {
        try {
            $invoice = Billing::send($c->tenant, $c->subject->ref, (float) $c->param('amount'), idempotencyKey: $c->key());
            return ActionResult::done('sent', ['invoice' => $invoice->number]);   // {last.invoice} in the next steps
        } catch (TemporaryError $e) {
            return ActionResult::retry($e->getMessage());                          // retried after retry_minutes × attempt
        } catch (\Throwable $e) {
            return ActionResult::fail($e->getMessage());                           // no retries
        }
    }
}
$registry = new ActionRegistry($logger);
$registry->register(new SendInvoice());
$catalog = new Catalog($registry);
```

Keys: `module.action` (`^[a-z][a-z0-9_]{1,30}\.[a-z][a-z0-9_]{1,40}$`). `$c->key()` is the same on every retry — use it as the
idempotency key. Param types: `text`, `textarea`, `number`, `bool`, `select`. Text params get placeholders filled.

When retries run out (or `fail`): `on_fail: task` gives a task to `fallback` (or the default assignee) — doing it continues the
process, cancelling it follows the `failed` line; `on_fail: line` follows the `failed` line at once.

## 8. The designer in the browser

Server side (one controller, any framework):

```php
// GET /processes/{key}/design
$draft = $definitions->openDraft($tenant, $key, $userId, $userName) ?? $definitions->create($tenant, 'New process', $userId, $userName);
$config = $designerConfig->designer($draft, $tenant, $locale, [
    'save' => "/processes/$key/save", 'publish' => "/processes/$key/publish", 'discard' => "/processes/$key/discard",
    'back' => '/processes', 'people' => '/people/search',
], publishedVersion: $store->latestPublished($tenant, $key)?->version, headers: ['X-CSRF-TOKEN' => $csrf]);

// POST /processes/{key}/save      → json($definitions->save($tenant, $key, $requestJson, $userId, $userName))   (use 'status' as HTTP code)
// POST /processes/{key}/publish   → json($definitions->publish($tenant, $key, $userId, $userName) + ['redirect' => '/processes'])
// POST /processes/{key}/discard   → $definitions->discard($tenant, $key); json(['redirect' => '/processes'])
// GET  /people/search?q=ann | ?ids=1,2   → json(['people' => [['id' => '1', 'name' => 'Anna']]])
```

Page:

```html
<link rel="stylesheet" href="/vendor/flow-designer/flow-designer.css">
<div id="flow-designer"></div>
<script type="application/json" id="flow-designer-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="/vendor/flow-designer/flow-designer.js"></script>
```

The bundle mounts itself on `#flow-designer` (or any element with `data-flow-designer data-config="<json script id>"`).
Manual mount with callbacks instead of URLs:

```js
window.FlowDesignerManual = true;   // before the bundle — no auto mount
FlowDesigner.mountDesigner(document.getElementById('editor'), config, {
  save: (payload) => api.post('/save', payload),            // must resolve to {status, json}
  publish: () => api.post('/publish'),
  discard: () => api.post('/discard'),
  searchPeople: (query, ids) => api.get('/people', {query, ids}).then(r => r.people),
  onPublished: (json) => router.push('/processes'),
  onChange: (graph) => preview(graph),
});
```

Requests send JSON with `X-Requested-With`, `X-CSRF-TOKEN` (from `<meta name="csrf-token">` if present) and your `headers`.
Methods are POST by default; change with `config.methods = {save: 'PUT'}`. Autosave runs 1.2 s after a change and sends
`revision`; a 409 reply shows "someone else changed the schema" with a "Save over" button (`force: true`).

Options of the config: `readOnly: true` (view only), `defaults: {assignee, notify_to, escalate_to}` (who for new steps).

**Look.** All colours are CSS variables on `.fd` — `--fd-accent`, `--fd-danger`, `--fd-surface`, `--fd-surface-2`, `--fd-bg`,
`--fd-ink`, `--fd-ink-2`, `--fd-muted`, `--fd-line`, `--fd-line-strong`, `--fd-radius`, `--fd-font`. Each falls back to a
`--ui-*` variable of the same name if your page has one. The editor height: `.fd { height: calc(100vh - 120px) }`.

**Help.** Each field has a "?" with an explanation. If your page has its own help widget that serves `.fh-btn[data-fh-text]`
and sets `window.OperatorFieldHelp = {ready: true}`, the designer uses it.

## 9. Run view and history

```php
$runMap = new RunMap($store, new Labels($catalog, $config, $translator));
$map = $runMap->build($instance, 'en');       // nodes states, traversed lines, current steps, done/total, log lines in words
$runConfig = $designerConfig->run($instance, $runMap, 'en');
```

```html
<div id="flow-run"></div>
<script type="application/json" id="flow-run-config"><?= json_encode($runConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
```

`$map['current']` lists running steps (with `retry: true` for actions — call `$engine->retryAction()`),
`$map['log']` the history (`at`, `node_name`, `line`, `user`). `PdoStore::instances($tenant, ['status' => 'running'])` lists runs.
The run config carries only what drawing needs — step types, translated names, positions and lines; step settings
(who, task texts, action parameters) never reach the browser.

### The schema in words

For a process page, a printout, an e-mail or an approval of the process by people who do not open the designer:

```php
$describe = new Describe($catalog, $config, $translator);
$out = $describe->describe($definition, $tenant, 'en', ['position' => $positions]);   // options of selectors loaded per tenant
echo $describe->text($definition, $tenant, 'en');                                       // the same as plain text
```

`$out['trigger']` — `{event, label, once}`; `$out['steps']` — in the order a run passes them (ends last, steps not reachable
from the start at the very end, `reachable: false`), each with `type_label`, translated `name`, `facts` — `{key, label, value}`
(who, fallback, due, escalate, close_on, checklist with `items`, wait_for, timeout, duration, rule / else, to, channels, action,
action_fail, subprocess with `process`, `process_name`, `wait`, `mode`, parallel, join, result) — and `exits` — `{to, to_name, outcomes, labels}`.
Durations come out as "2 days", "1 day 6 hours", "30 minutes" with the plural rules of each language (`Translator::choice()`).

## 10. Laravel

```bash
composer require ax0705/flow-designer
php artisan migrate                                       # creates flow_* tables
php artisan vendor:publish --tag=flow-designer-assets     # public/vendor/flow-designer
php artisan vendor:publish --tag=flow-designer-config     # optional
```

Everything is in the container: `Engine`, `Definitions`, `DesignerConfig`, `Describe`, `RunMap`, `Labels`, `Catalog`, `ActionRegistry`,
`Store` (PdoStore on your DB connection), `TaskGateway` (the `flow_tasks` table unless you bind yours), `Locker` (cache locks).
`flow:tick` is scheduled every minute and `flow:prune` daily (turn off: `schedule => false`).

```php
// app/Providers/AppServiceProvider.php
public function register(): void
{
    $this->app->singleton(\FlowDesigner\Contracts\Directory::class, \App\Flow\Directory::class);
    $this->app->singleton(\FlowDesigner\Contracts\Notifier::class, \App\Flow\Notifier::class);
    // $this->app->singleton(\FlowDesigner\Contracts\TaskGateway::class, \App\Flow\CrmTasks::class);
}

public function boot(): void
{
    $this->callAfterResolving(\FlowDesigner\Catalog::class, function (\FlowDesigner\Catalog $c) {
        $c->event('deal.won', __('Deal won'))->selector('role', __('Role'), Role::options());
    });
    $this->callAfterResolving(\FlowDesigner\Actions\ActionRegistry::class, fn ($r) => $r->register(new \App\Flow\SendInvoice()));
    Event::listen(DealWon::class, fn (DealWon $e) => app(\FlowDesigner\Engine::class)->event(
        (string) $e->deal->team_id, 'deal.won', ['type' => 'deal', 'ref' => (string) $e->deal->id, 'label' => $e->deal->title],
        ['amount' => $e->deal->amount], (string) auth()->id(), auth()->user()?->name, 'deal-won-' . $e->deal->id));
}
```

Controller of the designer — section 8 (`return response()->json($reply, $reply['status'])`).
Commands: `flow:tick`, `flow:install [--sql]`, `flow:prune [--days=30]`.

## 11. Texts and languages

The library ships English, Ukrainian, Polish, German, Lithuanian, Latvian, Estonian, Finnish and Crimean Tatar (`resources/lang/{en,uk,pl,de,lt,lv,et,fi,crh}.php`; Crimean Tatar in Latin script). Add a language or change any text:

```php
$translator = new Translator('en');
$translator->extend('es', require 'flow-designer-es.php');            // same structure as en.php
$translator->extend('en', ['designer' => ['types' => ['task' => 'To-do']]]);
```

Plural forms are separated by `|` in the order of the language rules: `$translator->choice('describe.days', 3, [], 'uk')` → "3 дні".

Pass the translator to `Engine`, `Definitions`, `DesignerConfig`, `Labels`. In Laravel: `vendor:publish --tag=flow-designer-lang`
then edit `lang/vendor/flow-designer/*.php`. `Config::$locales` — languages schema texts may be written in;
notifications carry every language, so each person can get their own.

## 12. Multi-tenancy, security, limits

* Every call takes `$tenant`; runs, drafts and tasks never cross tenants. A definition with `tenant = null` is shared (a template);
  a tenant's own definition with the same key wins.
* Your controllers check permissions (who may design, start, cancel). The library never trusts the graph from the browser:
  `Schema::normalize()` removes unknown fields, tags, unsafe URLs (only `https://`, `/path` or a `{data.*}` placeholder) and
  limits sizes; `Definitions::save()` rejects JSON over 400 KB. Links are checked again after `{placeholders}` are filled:
  backslashes, spaces and control characters are refused (`/\evil.com` would lead off your site) — `Support\Urls::safe()`.
* Pass the tenant to management calls made from requests: `$engine->cancel($id, $userId, $name, tenant: $tenant)` (also `pause`,
  `resume`, `retryAction`) — an id of another tenant is then ignored.
* Specific people of a schema — `Contracts\UserFilter` (above); select parameters of system actions take only the options
  your `params()` returns for the tenant, otherwise the action fails without running.
* Limits (Config): `maxNodes` 80, `maxEdges` 200, `maxAssignees` 20, `maxStepsPerRun` 200 (stops endless loops),
  `maxSubprocessDepth` 3, `maxSubprocessesPerCall` 100 (subprocesses one call may launch in total — a schema cannot fan out
  into thousands of processes), `maxPending` 200 decisions while paused.
* Print the config JSON with `JSON_HEX_TAG | JSON_HEX_AMP` (as in the examples) — it is inside a `<script>` tag.
* Event ids (`eventId`) are per tenant and remembered in `flow_inbox` (as a hash); the same event delivered twice, even at the
  same moment, is processed once (under a lock). Prune them (`PdoStore::pruneInbox(30)`, Laravel: `flow:prune`).

## 13. Recipes: vTiger CRM and other existing systems

* **Tenant:** a single-company CRM — `'main'`; multi-company — the company id.
* **Subject:** the record: `['type' => 'Potentials', 'ref' => $recordId, 'label' => $potentialName, 'user' => $assignedUserId]`.
* **Events:** call `$engine->event()` from the CRM's own event handlers (vTiger: an `VTEventHandler` on `vtiger.entity.aftersave`,
  compare old/new values to raise `deal.won`, `ticket.closed`…). Use `eventId` = record id + field + new value.
* **Tasks:** a `TaskGateway` that creates CRM activities (vTiger: Calendar / Events records with `external_key` in a custom field),
  and a handler on activity save that calls `taskFinished()` when the status becomes Completed.
* **Directory:** roles, groups (vTiger groups → `Assignment::queue('group:' . $groupId)` or the group's users), the record owner as a flag.
* **Designer page:** any admin page of the CRM that prints the config JSON and includes the two files; endpoints as in section 8.
* **Cron:** add `tick.php` to the CRM's cron (every minute).

## 14. Reference

| Class | Purpose |
|---|---|
| `Engine` | runs processes |
| `Schema` | `normalize()`, `trigger()`, `check()` (errors / warnings for publishing), `outcomes()`, `who()` |
| `Catalog`, `Config` | what your app offers; settings |
| `Designer\Definitions` | drafts, autosave, publish |
| `Designer\DesignerConfig` | JSON for `mountDesigner` / `mountRun` |
| `Designer\Describe` | the schema in words (structured and plain text) |
| `Run\RunMap`, `Support\Labels` | run state and words for people |
| `Storage\PdoStore`, `Storage\MemoryStore`, `Storage\SchemaInstaller` | storage |
| `Tasks\PdoTaskGateway` | ready task list |
| `Actions\*` | system actions |
| `Locks\*`, `Laravel\CacheLocker` | locks |
| `Support\Translator` | library texts |

Problem codes of `Schema::check()` (texts in `designer.problems.*`): `no_start`, `many_starts`, `no_end`, `into_start`, `from_end`,
`task_no_assignee`, `no_title`, `notify_no_to`, `wait_nothing`, `same_outcome_twice`, `unreachable`, `dead_end` (warning),
`join_single` (warning), `parallel_single` (warning), `subprocess_no_process`, `subprocess_self`, `subprocess_unknown`,
`action_no_action`, `action_unknown`, `action_param_missing`.

Failure reasons of a run (`Instance::$result` when `status = failed`): `no_assignee`, `no_start`, `loop`, `unknown_node`, `error`,
`unknown_type`, `subprocess_unavailable`, `subprocess_loop`.

Task keys: `{taskKeyPrefix}:{instanceId}:{node}[~{visit}][:{user}]`. Keys of other prefixes are ignored by `taskFinished()`.
