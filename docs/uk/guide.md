# Flow Designer — посібник розробника

Flow Designer — рушій бізнес-процесів (BPM) і візуальний конструктор для PHP 8.1+.
Люди малюють процес у браузері (кроки, лінії, хто що робить), рушій його виконує: ставить задачі людям, чекає подій,
перевіряє умови, робить паузи, запускає підпроцеси й дії вашої системи.

Бібліотека не залежить від фреймворку. У Laravel вона підключається сама (сервіс-провайдер, міграція, `flow:tick`);
у звичайному PHP ви створюєте кілька об'єктів самі.

Зміст

1. [Поняття](#1-поняття)
2. [Встановлення](#2-встановлення)
3. [Швидкий старт (звичайний PHP)](#3-швидкий-старт-звичайний-php)
4. [Формат схеми](#4-формат-схеми)
5. [API рушія](#5-api-рушія)
6. [Підключення вашого застосунку](#6-підключення-вашого-застосунку) — Catalog, Directory, TaskGateway, Notifier, Locker, Store
7. [Дії системи](#7-дії-системи)
8. [Конструктор у браузері](#8-конструктор-у-браузері)
9. [Перегляд процесу й історія](#9-перегляд-процесу-й-історія)
10. [Laravel](#10-laravel)
11. [Тексти й мови](#11-тексти-й-мови)
12. [Кілька організацій, безпека, межі](#12-кілька-організацій-безпека-межі)
13. [Рецепти: vTiger CRM та інші наявні системи](#13-рецепти-vtiger-crm-та-інші-наявні-системи)
14. [Довідник](#14-довідник)

---

## 1. Поняття

| Слово | Значення |
|---|---|
| **Definition** (схема) | Кроки (вузли), лінії (переходи), подія запуску. Має версії: публікація створює версію N+1; запущені раніше процеси доходять за своєю версією. |
| **Draft** (чернетка) | Схема, яку зараз редагують у конструкторі (одна на ключ процесу). Зберігається сама, публікується одним викликом. |
| **Instance** (запуск) | Одне виконання схеми про один **subject** (угоду, кандидата, звернення…). |
| **Subject** | Про що процес: `type`, `ref` (ваш id), `label` (для людей), `user` (людина, про яку процес; необов'язково). |
| **Step** | Крок запуску (один вузол можна пройти кілька разів). |
| **Tenant** | Ваша організація / акаунт / компанія. Усе ізольовано за tenant. Якщо організація одна — будь-яка стала, напр. `'main'`. |
| **Outcome** (результат) | Чим закінчився крок (`done`, `approved`, `timeout`, `won`…). Лінія може мати `on: результат`; лінія без `on` — «інакше». |
| **Catalog** | Що ваш застосунок пропонує конструктору: події, селектори «хто», канали сповіщень, дії. |

Види кроків: `start`, `end`, `task` (вид `task` або `approval`), `notify`, `condition`, `parallel`, `join`, `wait`, `timer`,
`subprocess`, `action`.

## 2. Встановлення

```bash
composer require ax0705/flow-designer
```

Потрібно: PHP 8.1+, ext-pdo, ext-json, ext-mbstring; база даних, яку підтримує PDO (MySQL / MariaDB, PostgreSQL, SQLite).
Laravel: 12 або 13 (11 працює, але вже не отримує виправлень безпеки). Усі тести виконуються після кожної зміни на PHP 8.1 – 8.5 з MySQL, PostgreSQL і SQLite.

Частина для браузера вже зібрана: `vendor/ax0705/flow-designer/dist/flow-designer.js` і `flow-designer.css`
(React і бібліотека схем — усередині, більше нічого встановлювати не треба). Скопіюйте обидва файли в публічну теку
(Laravel: `php artisan vendor:publish --tag=flow-designer-assets`).

## 3. Швидкий старт (звичайний PHP)

```php
use FlowDesigner\{Catalog, Config, Engine, Schema};
use FlowDesigner\Designer\{Definitions, DesignerConfig};
use FlowDesigner\Storage\{PdoStore, SchemaInstaller};
use FlowDesigner\Tasks\PdoTaskGateway;
use FlowDesigner\Locks\MysqlLocker;

$pdo = new PDO('mysql:host=127.0.0.1;dbname=app;charset=utf8mb4', $user, $password);
(new SchemaInstaller($pdo, 'flow_'))->install();          // один раз (повторно — безпечно)

$catalog = (new Catalog())
    ->event('deal.won', ['en' => 'Deal won', 'uk' => 'Угоду виграно'])
    ->selector('role', 'Роль', [['value' => 'sales', 'label' => 'Продажі'], ['value' => 'boss', 'label' => 'Керівник']]);
$config  = new Config(locales: ['uk', 'en'], locale: 'uk');
$store   = new PdoStore($pdo, 'flow_');
$tasks   = new PdoTaskGateway($pdo, 'flow_');               // або ваш власний список задач (розділ 6)
$engine  = new Engine($store, $config, $catalog, new MyDirectory(), $tasks, locker: new MysqlLocker($pdo));
$definitions = new Definitions($store, new Schema($catalog, $config));
```

У застосунку щось сталося — повідомте рушій:

```php
$engine->event('main', 'deal.won', ['type' => 'deal', 'ref' => (string) $deal->id, 'label' => $deal->title], ['amount' => $deal->amount],
    actorId: (string) $user->id, actorName: $user->name, eventId: 'deal-won-' . $deal->id);
```

Людина виконала задачу:

```php
$finished = $tasks->finish('main', $taskId, 'approved', (string) $user->id, $user->name, $note);
if ($finished) { $engine->taskFinished($finished); }
```

Щохвилини (cron):

```bash
* * * * * php /path/to/tick.php      # $engine->tick();
```

Повний маленький застосунок — у [`examples/plain-php`](../../examples/plain-php): список процесів, конструктор,
запуск, мої задачі, перегляд процесу — `php -S 127.0.0.1:8090 -t examples/plain-php`.

## 4. Формат схеми

Граф схеми — звичайний JSON (його пише конструктор; можна писати й у коді):

```json
{
  "nodes": {
    "start":  {"type": "start", "name": {"uk": "Угоду виграно"}},
    "check":  {"type": "condition", "rules": [{"if": ["data.amount", ">=", "10000"], "then": "big"}], "else": "small"},
    "ok":     {"type": "task", "kind": "approval", "title": "Погодити {subject}", "assignee": {"role": "boss"}, "due_hours": 8,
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

Id вузлів: `^[a-z][a-z0-9_]{0,40}$`. Результати: `^[a-z][a-z0-9_]{0,31}$`. Кожен вузол може мати `name` і `ui: {x, y}` (місце в конструкторі).
Завжди пропускайте граф через `Schema::normalize()` (конструктор і `Definitions` роблять це самі) — він прибирає все невідоме й небезпечне.

### Тексти

Будь-який текст — рядок або `{мова: текст}`. Підстановки: `{subject}`, `{data.поле}`, `{vars.actor_name}`, `{last.поле}`.
`data` — дані, передані при запуску / події; `vars` — хто діяв останнім (`actor`, `actor_name`); `last` — дані останньої
події / результату дії. Рядки з `flow::` — тексти бібліотеки; ваші ключі (напр. `app::hiring.title`) перекладає `Config::$textResolver`.

### Вузли

| Вид | Поля | Результати |
|---|---|---|
| `start` | — | — |
| `end` | `result` (за замовчуванням `done`) — результат запуску | — |
| `task` | `kind` (`task`/`approval`), `title`, `description`, `assignee` (хто), `fallback` (хто, якщо нікого не знайдено), `priority` 1–4, `due_hours`, `url`, `checklist` [тексти], `escalate: {after_hours, to: хто}`, `close_on: {подія: результат}` | задача: `done`, `cancelled`; погодження: `approved`, `returned`, `rejected`, `cancelled`; плюс результати `close_on` |
| `notify` | `to` (хто), `title`, `body`, `channels` [ключі], `url` | одразу далі |
| `condition` | `rules: [{if: [шлях, оператор, значення], then: результат}]`, `else` | значення `then` і `else` |
| `parallel` | — | усі лінії запускаються одночасно |
| `join` | — | чекає всі гілки, що сюди ведуть |
| `wait` | `events: {подія: результат}`, `timeout_hours` (0 — без обмеження) | результати подій, `timeout` |
| `timer` | `days`, `hours` | далі, коли час минув |
| `subprocess` | `process` (ключ), `wait` (за замовчуванням true) | `result` кінця підпроцесу, `cancelled`, `failed`; `launched`, якщо `wait: false` |
| `action` | `action` (ключ), `params`, `retries` 0–10, `retry_minutes`, `on_fail` (`task`/`line`), `fallback` (хто) | результати дії, `failed` |

Оператори умов: `=`, `!=`, `in`, `not_in`, `>`, `>=`, `<`, `<=`, `empty`, `not_empty`, `contains`. Шляхи: `data.*`, `vars.*`, `last.*`, `subject`.

### «Хто»

```json
{"role": "sales", "owner": true, "actor": true, "subject": true, "users": ["17", "42"]}
```

* `actor` — хто діяв останнім (запустив процес, вирішив попередню задачу, надіслав подію);
* `subject` — `user` предмета процесу;
* `users` — конкретні люди (ваші id рядками);
* будь-який інший ключ — **селектор**, оголошений у Catalog; ваш `Directory` перетворює його на людей або чергу.

Якщо «хто» нікого не знаходить — береться `fallback`, потім `Config::$defaultAssignee`; якщо й тоді нікого — запуск
завершується помилкою `no_assignee`.

## 5. API рушія

```php
$engine->start($ключАбоСхема, $tenant, $subject, $data = [], $actorId = null, $actorName = null): Instance
$engine->event($tenant, $подія, $subject, $data = [], $actorId = null, $actorName = null, $eventId = null): array
       // ['advanced' => n, 'started' => n, 'duplicate' => bool]
$engine->taskFinished(TaskFinished $finished): bool
$engine->tick(int $limit = 500): array                    // ['woken' => n, 'escalated' => n] — щохвилини
$engine->cancel($instance, $actorId, $actorName): bool    // зупиняє запуск, скасовує його задачі й підпроцеси
$engine->pause($instance, …) / $engine->resume($instance, …)
$engine->retryAction($instance, $nodeId, …)               // дія не вдалася — спробувати зараз
```

`event()` робить дві речі: рухає далі запуски цього subject, що чекають на подію (кроки `wait`, задачі з `close_on`),
і запускає процеси, подія запуску яких — ця подія. Передавайте `eventId`, якщо та сама подія може прийти двічі (вебхуки, черги).

Призупинений запуск лишає задачі відкритими; рішення й події запам'ятовуються й застосовуються після `resume()`.

`tick()` будить таймери й строки очікування, повторює дії, надсилає нагадування про прострочені задачі. Запускайте щохвилини
(Laravel сам планує `flow:tick`). Кілька серверів — спільне блокування (MysqlLocker / CacheLocker), cron достатньо на одному.

## 6. Підключення вашого застосунку

### Catalog

```php
$catalog = (new Catalog($actions))
    ->event('deal.won', ['uk' => 'Угоду виграно'])                          // події запуску / очікування
    ->allowAnyEvent()                                                       // за бажанням: приймати й неоголошені події
    ->selector('role', 'Роль', $roles)                                      // хто: один з варіантів → Directory
    ->selector('team', 'Команда', $teams, queue: true)                      // одна задача на всю групу
    ->flag('owner', 'Відповідальний за угоду')                              // хто: так/ні → Directory
    ->channel('inbox', 'У застосунку')->channel('email', 'Пошта')           // канали сповіщень
    ->outcome('won', 'Угоду виграно')                                       // назви ваших результатів
    ->paths(['subject', 'data.amount', 'data.stage'])                       // поля, що пропонуються в умовах
    ->subprocesses(fn (string $tenant) => [['key' => 'onboarding', 'label' => 'Адаптація', 'results' => ['done']]]);
```

### Directory — хто такий «role: sales»

```php
final class MyDirectory implements FlowDesigner\Contracts\Directory
{
    public function resolve(string $tenant, array $selectors, Instance $instance, int $limit): Assignment
    {
        if (isset($selectors['team'])) return Assignment::queue('team:' . $selectors['team']);   // одна спільна задача
        $ids = [];
        if (isset($selectors['role'])) $ids = [...$ids, ...User::idsWithRole($tenant, $selectors['role'], $limit)];
        if (!empty($selectors['owner'])) $ids[] = Deal::ownerId($instance->subjectRef);
        return Assignment::users($ids);
    }
}
```

Сюди приходять лише ключі селекторів (`actor`, `subject`, `users` обробляє рушій). Селектор із варіантами приймає лише один
із них — значення, вписане в схему, якого серед варіантів немає, відкидається.

**Конкретні люди.** «Кому → люди» містить id людей, які вписав автор схеми. У застосунку з кількома організаціями
реалізуйте `Contracts\UserFilter` у своєму Directory — рушій залишить лише людей цієї організації:

```php
final class MyDirectory implements Directory, UserFilter
{
    public function allowedUsers(string $tenant, array $ids): array
    {
        return User::where('tenant_id', $tenant)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();
    }
    // resolve() — як вище
}
```

### TaskGateway — куди йдуть задачі

Готовий `PdoTaskGateway` (таблиця `flow_tasks`) або ваш власний список задач / активності CRM:

```php
final class CrmTasks implements FlowDesigner\Contracts\TaskGateway
{
    public function open(TaskRequest $t): bool
    {
        // $t->key унікальний і сталий — збережіть його з задачею; той самий ключ двічі не має створювати другу задачу.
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
// Людина виконала активність:
$engine->taskFinished(new TaskFinished($tenant, $activity->external_key, 'done', $userId, $userName, $note));
```

Не викликайте `taskFinished()` для закриттів, які зробив сам рушій (`close()`). Рушій приймає лише результати, які пропонує крок, —
`done` для задачі, `approved` / `returned` / `rejected` для погодження, `cancelled` для будь-якого, — тож людина не вибере лінію,
надіславши інший результат; ваш шлюз задач однаково має перевіряти, що це виконавець задачі.

### Notifier

```php
final class MyNotifier implements FlowDesigner\Contracts\Notifier
{
    public function send(Notification $n): bool
    {
        foreach ($n->users as $id) {
            $user = User::where('tenant_id', $n->tenant)->find($id);   // завжди в межах організації
            if ($user === null) continue;
            Mail::to($user)->send(new FlowMessage($n->title($user->locale), $n->body($user->locale), $n->url));
        }
        return true;
    }
}
```

`$n->type` — `notify` або `escalation`; `$n->channels` — ключі каналів, вибрані в схемі.

### Locker

`NullLocker` (один обробник), `FileLocker($dir)` (один сервер), `MysqlLocker($pdo)`, `Laravel\CacheLocker` (спільний кеш).
Усі повторно-вхідні. Справжнє блокування потрібне, щойно веб-запити й cron можуть торкатися того самого процесу. Дії системи
виконуються під блокуванням: час життя `CacheLocker` (за замовчуванням 600 с) має бути довшим за найповільнішу дію.

### Store

`PdoStore` тримає все в 5 таблицях (+ `flow_tasks`). Щоб тримати процеси у своїх таблицях, реалізуйте `Contracts\Store`
(і `Contracts\DefinitionStore` для конструктора); `MemoryStore` — короткий зрозумілий приклад.
`SchemaInstaller::statements($driver, $prefix)` повертає SQL, якщо ви робите міграції самі.

### Годинник, id

`Contracts\Clock` (у тестах — `Support\FrozenClock` з `travel('+2 hours')`), `Contracts\IdGenerator` (за замовчуванням — 10 випадкових символів).

## 7. Дії системи

Дія — те, що ваша система робить сама як крок: надіслати рахунок, створити звернення, викликати API.

```php
final class SendInvoice implements FlowDesigner\Actions\Action
{
    public function key(): string { return 'billing.send_invoice'; }

    public function describe(string $locale): array
    {
        return ['title' => 'Надіслати рахунок', 'description' => 'Створює рахунок і надсилає клієнту.', 'outcomes' => ['sent' => 'рахунок надіслано']];
    }

    public function params(string $tenant, string $locale): array
    {
        return [
            ['name' => 'amount', 'type' => 'number', 'label' => 'Сума', 'help' => 'Працюють підстановки, напр. {data.amount}', 'required' => true],
            ['name' => 'template', 'type' => 'select', 'label' => 'Шаблон', 'options' => [['value' => 'short', 'label' => 'Короткий']]],
        ];
    }

    public function run(ActionContext $c): ActionResult
    {
        try {
            $invoice = Billing::send($c->tenant, $c->subject->ref, (float) $c->param('amount'), idempotencyKey: $c->key());
            return ActionResult::done('sent', ['invoice' => $invoice->number]);   // {last.invoice} у наступних кроках
        } catch (TemporaryError $e) {
            return ActionResult::retry($e->getMessage());                          // повтор через retry_minutes × спроба
        } catch (\Throwable $e) {
            return ActionResult::fail($e->getMessage());                           // без повторів
        }
    }
}
$registry = new ActionRegistry($logger);
$registry->register(new SendInvoice());
$catalog = new Catalog($registry);
```

Ключі: `модуль.дія` (`^[a-z][a-z0-9_]{1,30}\.[a-z][a-z0-9_]{1,40}$`). `$c->key()` однаковий у кожній спробі — використовуйте
його як ключ ідемпотентності. Види полів: `text`, `textarea`, `number`, `bool`, `select`. У текстових полях працюють підстановки.

Коли повтори скінчились (або `fail`): `on_fail: task` ставить задачу `fallback` (або відповідальному за замовчуванням) —
виконали задачу — процес іде далі, скасували — йде лінією `failed`; `on_fail: line` — одразу лінією `failed`.

## 8. Конструктор у браузері

Сервер (один контролер, будь-який фреймворк):

```php
// GET /processes/{key}/design
$draft = $definitions->openDraft($tenant, $key, $userId, $userName) ?? $definitions->create($tenant, 'Новий процес', $userId, $userName);
$config = $designerConfig->designer($draft, $tenant, $locale, [
    'save' => "/processes/$key/save", 'publish' => "/processes/$key/publish", 'discard' => "/processes/$key/discard",
    'back' => '/processes', 'people' => '/people/search',
], publishedVersion: $store->latestPublished($tenant, $key)?->version, headers: ['X-CSRF-TOKEN' => $csrf]);

// POST /processes/{key}/save      → json($definitions->save($tenant, $key, $json, $userId, $userName))   (поле 'status' — HTTP-код)
// POST /processes/{key}/publish   → json($definitions->publish($tenant, $key, $userId, $userName) + ['redirect' => '/processes'])
// POST /processes/{key}/discard   → $definitions->discard($tenant, $key); json(['redirect' => '/processes'])
// GET  /people/search?q=ан | ?ids=1,2   → json(['people' => [['id' => '1', 'name' => 'Анна']]])
```

Сторінка:

```html
<link rel="stylesheet" href="/vendor/flow-designer/flow-designer.css">
<div id="flow-designer"></div>
<script type="application/json" id="flow-designer-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="/vendor/flow-designer/flow-designer.js"></script>
```

Бандл сам монтується на `#flow-designer` (або на будь-який елемент з `data-flow-designer data-config="<id JSON-скрипта>"`).
Ручне монтування з колбеками замість адрес:

```js
window.FlowDesignerManual = true;   // до бандла — без автоматичного монтування
FlowDesigner.mountDesigner(document.getElementById('editor'), config, {
  save: (payload) => api.post('/save', payload),            // має повернути {status, json}
  publish: () => api.post('/publish'),
  discard: () => api.post('/discard'),
  searchPeople: (query, ids) => api.get('/people', {query, ids}).then(r => r.people),
  onPublished: (json) => router.push('/processes'),
  onChange: (graph) => preview(graph),
});
```

Запити надсилають JSON із `X-Requested-With`, `X-CSRF-TOKEN` (з `<meta name="csrf-token">`, якщо є) і вашими `headers`.
Метод за замовчуванням — POST; змінити: `config.methods = {save: 'PUT'}`. Автозбереження — через 1,2 с після зміни, з `revision`;
відповідь 409 показує «схему змінив хтось інший» і кнопку «Зберегти поверх» (`force: true`).

Параметри конфігу: `readOnly: true` (лише перегляд), `defaults: {assignee, notify_to, escalate_to}` («хто» для нових кроків).

**Вигляд.** Усі кольори — CSS-змінні на `.fd`: `--fd-accent`, `--fd-danger`, `--fd-surface`, `--fd-surface-2`, `--fd-bg`,
`--fd-ink`, `--fd-ink-2`, `--fd-muted`, `--fd-line`, `--fd-line-strong`, `--fd-radius`, `--fd-font`. Кожна бере однойменну
змінну `--ui-*`, якщо вона є на сторінці. Висота редактора: `.fd { height: calc(100vh - 120px) }`.

**Підказки.** Біля кожного поля є «?» з поясненням. Якщо на сторінці є свій механізм підказок, що обслуговує `.fh-btn[data-fh-text]`
і ставить `window.OperatorFieldHelp = {ready: true}`, конструктор користується ним.

## 9. Перегляд процесу й історія

```php
$runMap = new RunMap($store, new Labels($catalog, $config, $translator));
$map = $runMap->build($instance, 'uk');       // стан кроків, пройдені лінії, що виконується, done/total, журнал словами
$runConfig = $designerConfig->run($instance, $runMap, 'uk');
```

```html
<div id="flow-run"></div>
<script type="application/json" id="flow-run-config"><?= json_encode($runConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
```

`$map['current']` — кроки, що виконуються (`retry: true` для дій — викликайте `$engine->retryAction()`),
`$map['log']` — історія (`at`, `node_name`, `line`, `user`). `PdoStore::instances($tenant, ['status' => 'running'])` — список запусків.
У налаштуваннях перегляду — лише те, що треба для малювання: види кроків, перекладені назви, розташування й лінії; налаштування кроків
(кому, тексти задач, параметри дій) у браузер не потрапляють.

### Схема словами

Для сторінки процесу, друку, листа чи погодження процесу людьми, які не відкривають конструктор:

```php
$describe = new Describe($catalog, $config, $translator);
$out = $describe->describe($definition, $tenant, 'uk', ['position' => $positions]);   // варіанти селекторів, що вантажаться для організації
echo $describe->text($definition, $tenant, 'uk');                                       // те саме простим текстом
```

`$out['trigger']` — `{event, label, once}`; `$out['steps']` — у порядку проходження (кінці — після решти, недосяжні від початку —
в самому кінці, `reachable: false`), кожен із `type_label`, перекладеною `name`, `facts` — `{key, label, value}`
(who, fallback, due, escalate, close_on, checklist з `items`, wait_for, timeout, duration, rule / else, to, channels, action,
action_fail, subprocess з `process`, `process_name`, `wait`, `mode`, parallel, join, result) — і `exits` — `{to, to_name, outcomes, labels}`.
Тривалість — «2 дні», «1 день 6 годин», «30 хвилин» за правилами множини кожної мови (`Translator::choice()`).

## 10. Laravel

```bash
composer require ax0705/flow-designer
php artisan migrate                                       # таблиці flow_*
php artisan vendor:publish --tag=flow-designer-assets     # public/vendor/flow-designer
php artisan vendor:publish --tag=flow-designer-config     # за бажанням
```

Усе — у контейнері: `Engine`, `Definitions`, `DesignerConfig`, `Describe`, `RunMap`, `Labels`, `Catalog`, `ActionRegistry`,
`Store` (PdoStore на вашому підключенні до БД), `TaskGateway` (таблиця `flow_tasks`, якщо не прив'язали свій), `Locker` (блокування кешу).
`flow:tick` планується щохвилини, `flow:prune` — щодня (вимкнути: `schedule => false`).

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
        $c->event('deal.won', __('Угоду виграно'))->selector('role', __('Роль'), Role::options());
    });
    $this->callAfterResolving(\FlowDesigner\Actions\ActionRegistry::class, fn ($r) => $r->register(new \App\Flow\SendInvoice()));
    Event::listen(DealWon::class, fn (DealWon $e) => app(\FlowDesigner\Engine::class)->event(
        (string) $e->deal->team_id, 'deal.won', ['type' => 'deal', 'ref' => (string) $e->deal->id, 'label' => $e->deal->title],
        ['amount' => $e->deal->amount], (string) auth()->id(), auth()->user()?->name, 'deal-won-' . $e->deal->id));
}
```

Контролер конструктора — розділ 8 (`return response()->json($reply, $reply['status'])`).
Команди: `flow:tick`, `flow:install [--sql]`, `flow:prune [--days=30]`.

## 11. Тексти й мови

У бібліотеці — англійська, українська, польська, німецька, литовська, латиська, естонська, фінська й кримськотатарська (`resources/lang/{en,uk,pl,de,lt,lv,et,fi,crh}.php`; кримськотатарська — латинкою). Додати мову або змінити будь-який текст:

```php
$translator = new Translator('en');
$translator->extend('es', require 'flow-designer-es.php');            // та сама структура, що en.php
$translator->extend('uk', ['designer' => ['types' => ['task' => 'Доручення']]]);
```

Форми множини — через `|` у порядку правил мови: `$translator->choice('describe.days', 3, [], 'uk')` → «3 дні».

Передайте перекладач у `Engine`, `Definitions`, `DesignerConfig`, `Labels`. У Laravel: `vendor:publish --tag=flow-designer-lang`,
далі правте `lang/vendor/flow-designer/*.php`. `Config::$locales` — мови, якими можна писати тексти схеми;
сповіщення містять усі мови, тож кожна людина може отримати своєю.

## 12. Кілька організацій, безпека, межі

* Кожен виклик приймає `$tenant`; запуски, чернетки й задачі ніколи не перетинають організації. Схема з `tenant = null` —
  спільна (шаблон); власна схема організації з тим самим ключем має пріоритет.
* Права перевіряють ваші контролери (хто конструює, запускає, зупиняє). Бібліотека не довіряє графу з браузера:
  `Schema::normalize()` прибирає невідомі поля, теги, небезпечні адреси (лише `https://`, `/шлях` або підстановка `{data.*}`)
  і обмежує розміри; `Definitions::save()` відхиляє JSON понад 400 КБ. Посилання перевіряються ще раз після підстановок
  `{…}`: зворотна коса риска, пробіли й керівні символи — відмова (`/\evil.com` вивело б за межі сайту) — `Support\Urls::safe()`.
* У виклики керування із запитів передавайте організацію: `$engine->cancel($id, $userId, $name, tenant: $tenant)` (також `pause`,
  `resume`, `retryAction`) — id чужої організації тоді ігнорується.
* Конкретні люди схеми — `Contracts\UserFilter` (вище); параметри-списки дій системи приймають лише варіанти, які ваш `params()`
  повертає для організації, інакше дія не виконується й завершується помилкою.
* Межі (Config): `maxNodes` 80, `maxEdges` 200, `maxAssignees` 20, `maxStepsPerRun` 200 (зупиняє нескінченні цикли),
  `maxSubprocessDepth` 3, `maxSubprocessesPerCall` 100 (скільки підпроцесів усього може запустити один виклик — схема не
  розростеться в тисячі процесів), `maxPending` 200 рішень під час паузи.
* Друкуйте JSON конфігу з `JSON_HEX_TAG | JSON_HEX_AMP` (як у прикладах) — він усередині тегу `<script>`.
* Id подій (`eventId`) — окремо для кожної організації, запам'ятовуються в `flow_inbox` (хешем); та сама подія, доставлена
  двічі навіть одночасно, обробляється один раз (під блокуванням). Чистіть їх (`PdoStore::pruneInbox(30)`, Laravel: `flow:prune`).

## 13. Рецепти: vTiger CRM та інші наявні системи

* **Tenant:** CRM однієї компанії — `'main'`; кількох — id компанії.
* **Subject:** запис CRM: `['type' => 'Potentials', 'ref' => $recordId, 'label' => $potentialName, 'user' => $assignedUserId]`.
* **Події:** викликайте `$engine->event()` з власних обробників подій CRM (vTiger: `VTEventHandler` на `vtiger.entity.aftersave`;
  порівнюйте старі й нові значення, щоб видати `deal.won`, `ticket.closed`…). `eventId` = id запису + поле + нове значення.
* **Задачі:** `TaskGateway`, що створює активності CRM (vTiger: записи Calendar / Events з `external_key` у власному полі),
  і обробник збереження активності, що викликає `taskFinished()`, коли статус стає «Completed».
* **Directory:** ролі, групи (групи vTiger → `Assignment::queue('group:' . $groupId)` або користувачі групи), відповідальний за запис — прапорцем.
* **Сторінка конструктора:** будь-яка адмін-сторінка CRM, що друкує JSON конфігу й підключає два файли; адреси — як у розділі 8.
* **Cron:** додайте `tick.php` у cron CRM (щохвилини).

## 14. Довідник

| Клас | Призначення |
|---|---|
| `Engine` | виконує процеси |
| `Schema` | `normalize()`, `trigger()`, `check()` (помилки / попередження перед публікацією), `outcomes()`, `who()` |
| `Catalog`, `Config` | що пропонує ваш застосунок; налаштування |
| `Designer\Definitions` | чернетки, автозбереження, публікація |
| `Designer\DesignerConfig` | JSON для `mountDesigner` / `mountRun` |
| `Designer\Describe` | схема словами (структуровано й простим текстом) |
| `Run\RunMap`, `Support\Labels` | стан запуску й слова для людей |
| `Storage\PdoStore`, `Storage\MemoryStore`, `Storage\SchemaInstaller` | зберігання |
| `Tasks\PdoTaskGateway` | готовий список задач |
| `Actions\*` | дії системи |
| `Locks\*`, `Laravel\CacheLocker` | блокування |
| `Support\Translator` | тексти бібліотеки |

Коди проблем `Schema::check()` (тексти — `designer.problems.*`): `no_start`, `many_starts`, `no_end`, `into_start`, `from_end`,
`task_no_assignee`, `no_title`, `notify_no_to`, `wait_nothing`, `same_outcome_twice`, `unreachable`, `dead_end` (попередження),
`join_single` (попередження), `parallel_single` (попередження), `subprocess_no_process`, `subprocess_self`, `subprocess_unknown`,
`action_no_action`, `action_unknown`, `action_param_missing`.

Причини помилки запуску (`Instance::$result` при `status = failed`): `no_assignee`, `no_start`, `loop`, `unknown_node`, `error`,
`unknown_type`, `subprocess_unavailable`, `subprocess_loop`.

Ключі задач: `{taskKeyPrefix}:{instanceId}:{node}[~{visit}][:{user}]`. Ключі з іншим префіксом `taskFinished()` ігнорує.
