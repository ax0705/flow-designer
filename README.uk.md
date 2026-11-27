# Flow Designer

[![tests](https://github.com/ax0705/flow-designer/actions/workflows/tests.yml/badge.svg)](https://github.com/ax0705/flow-designer/actions/workflows/tests.yml)

**Візуальний конструктор бізнес-процесів і рушій процесів для PHP 8.1+.** Намалюйте процес у браузері — задачі людям,
погодження, умови, таймери, очікування подій, паралельні гілки, підпроцеси, дії вашої системи — опублікуйте,
і рушій його виконає. Працює з **Laravel** і **звичайним PHP** (будь-який фреймворк, будь-яка CRM).

[English](README.md) · [Посібник розробника](docs/uk/guide.md) · [Developer guide](docs/en/guide.md) · [Демо-застосунок](examples/plain-php)

![Конструктор](docs/designer.png)

## Можливості

* **Конструктор перетягуванням** (React + xyflow, уже зібраний — Node.js не потрібен): палітра з 12 видів кроків, лінії з результатами,
  панель властивостей з «?» біля кожного поля, перевірка схеми на льоту, автозбереження з виявленням конфліктів, версії, чернетки.
* **Рушій:** задачі й погодження (погодити / повернути / відхилити), «хто» — ваші ролі, групи (одна спільна задача) і конкретні люди,
  запасні виконавці, строки й нагадування, умови, паралельно + злиття, таймери, очікування подій зі строком,
  задачі, що закриваються самі за подією, підпроцеси з результатами, дії системи з повторами, пауза / продовження / зупинка.
* **Схема словами** (`Describe`): кроки по порядку, хто що робить, строки, куди веде кожен результат — для сторінки процесу, друку чи листа.
* **Перегляд запуску:** схема зі станом кожного кроку й лініями, якими пройшов процес; історія словами.
* **Ваш застосунок головний:** події, ролі, список задач, сповіщення й дії — невеликі інтерфейси, які ви реалізуєте
  (або беріть готову SQL-таблицю задач). Кілька організацій. Тексти будь-якою мовою (у комплекті: англійська, українська, польська, німецька, литовська, латиська, естонська, фінська, кримськотатарська).
* **Зберігання:** MySQL / MariaDB, PostgreSQL, SQLite через PDO — або ваші власні таблиці.

## Встановлення

```bash
composer require ax0705/flow-designer
```

Перевіряється після кожної зміни: PHP 8.1 – 8.5; Laravel 12 і 13 (11 працює, але вже не отримує виправлень безпеки); MySQL 8, PostgreSQL 17, SQLite.

## За 30 рядків (звичайний PHP)

```php
use FlowDesigner\{Catalog, Config, Engine, Schema};
use FlowDesigner\Designer\{Definitions, DesignerConfig};
use FlowDesigner\Locks\FileLocker;
use FlowDesigner\Storage\{PdoStore, SchemaInstaller};
use FlowDesigner\Tasks\PdoTaskGateway;

$pdo = new PDO('sqlite:' . __DIR__ . '/flow.sqlite');
(new SchemaInstaller($pdo))->install();

$catalog = (new Catalog())->event('deal.won', 'Угоду виграно')->selector('role', 'Роль', [['value' => 'sales', 'label' => 'Продажі']]);
$config  = new Config(locales: ['uk'], locale: 'uk');
$store   = new PdoStore($pdo);
$tasks   = new PdoTaskGateway($pdo);
$engine  = new Engine($store, $config, $catalog, new MyDirectory(), $tasks, locker: new FileLocker(__DIR__ . '/locks'));

// сторінка конструктора: надрукуйте JSON (new DesignerConfig($catalog, $config))->designer($draft, 'main', 'uk', $urls)
// + <script src="vendor/ax0705/flow-designer/dist/flow-designer.js">; збереження й публікація — через Definitions.

$engine->event('main', 'deal.won', ['type' => 'deal', 'ref' => '42', 'label' => 'Продовження ACME']);  // щось сталося
$finished = $tasks->finish('main', $taskId, 'approved', $userId);                                      // людина вирішила
$engine->taskFinished($finished);
$engine->tick();                                                                                       // щохвилини (cron)
```

## Laravel

```bash
composer require ax0705/flow-designer
php artisan migrate
php artisan vendor:publish --tag=flow-designer-assets
```

Сервіс-провайдер реєструє все (`Engine`, `Definitions`, `DesignerConfig`…) і планує `flow:tick`.
Прив'яжіть свої `Directory` / `Notifier` / `TaskGateway` і заповніть `Catalog` — див. [посібник](docs/uk/guide.md#10-laravel).

## Демо

```bash
git clone https://github.com/ax0705/flow-designer && cd flow-designer && composer install
php -S 127.0.0.1:8090 -t examples/plain-php
```

## Розробка

```bash
composer install && vendor/bin/phpunit      # тести PHP (SQLite)
FLOW_TEST_DSN='pgsql:host=127.0.0.1;dbname=flow' FLOW_TEST_USER=… FLOW_TEST_PASSWORD=… vendor/bin/phpunit   # на справжній базі
npm install && npm run build                # перезбирає dist/ (результат комітиться)
```

## Ліцензія

MIT © ax0705
