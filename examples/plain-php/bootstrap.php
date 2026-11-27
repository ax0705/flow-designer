<?php

declare(strict_types=1);

// Flow Designer in a plain PHP application: everything is wired here, index.php only routes requests.
// Run:  php -S 127.0.0.1:8090 -t examples/plain-php      then open http://127.0.0.1:8090

use FlowDesigner\Actions\Action;
use FlowDesigner\Actions\ActionContext;
use FlowDesigner\Actions\ActionRegistry;
use FlowDesigner\Actions\ActionResult;
use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Contracts\Directory;
use FlowDesigner\Designer\Definitions;
use FlowDesigner\Designer\DesignerConfig;
use FlowDesigner\Engine;
use FlowDesigner\Locks\FileLocker;
use FlowDesigner\Model\Instance;
use FlowDesigner\Run\RunMap;
use FlowDesigner\Schema;
use FlowDesigner\Storage\PdoStore;
use FlowDesigner\Storage\SchemaInstaller;
use FlowDesigner\Support\Assignment;
use FlowDesigner\Support\Labels;
use FlowDesigner\Support\Translator;
use FlowDesigner\Tasks\PdoTaskGateway;

require __DIR__ . '/../../vendor/autoload.php';

session_start();

// ---- your application's users and roles (here — a fixed list) ----
const USERS = ['anna' => 'Anna (sales)', 'boris' => 'Boris (sales)', 'chief' => 'Chief', 'olena' => 'Olena (support)'];
const ROLES = ['sales' => ['anna', 'boris'], 'boss' => ['chief']];
const TENANT = 'demo';

function me(): string
{
    return $_SESSION['user'] ??= 'anna';
}

final class DemoDirectory implements Directory
{
    public function resolve(string $tenant, array $selectors, Instance $instance, int $limit): Assignment
    {
        if (!empty($selectors['team'])) {
            return Assignment::queue('team:' . $selectors['team']);
        }

        return Assignment::users(ROLES[(string) ($selectors['role'] ?? '')] ?? []);
    }
}

final class SendInvoice implements Action
{
    public function key(): string
    {
        return 'billing.send_invoice';
    }

    public function describe(string $locale): array
    {
        return $locale === 'uk'
            ? ['title' => 'Надіслати рахунок', 'description' => 'Створює рахунок і надсилає клієнту.', 'outcomes' => ['sent' => 'рахунок надіслано']]
            : ['title' => 'Send an invoice', 'description' => 'Creates an invoice and emails it to the client.', 'outcomes' => ['sent' => 'invoice sent']];
    }

    public function params(string $tenant, string $locale): array
    {
        return [['name' => 'amount', 'type' => 'number', 'label' => $locale === 'uk' ? 'Сума' : 'Amount', 'help' => '', 'required' => true]];
    }

    public function run(ActionContext $context): ActionResult
    {
        file_put_contents(__DIR__ . '/invoices.log', date('c') . ' ' . $context->key() . ' ' . $context->param('amount') . "\n", FILE_APPEND);

        return ActionResult::done('sent', ['invoice' => 'INV-' . substr(md5($context->key()), 0, 6)]);
    }
}

$locale = in_array($_GET['lang'] ?? $_SESSION['lang'] ?? 'en', ['en', 'uk'], true) ? ($_GET['lang'] ?? $_SESSION['lang'] ?? 'en') : 'en';
$_SESSION['lang'] = $locale;

$pdo = new PDO('sqlite:' . __DIR__ . '/demo.sqlite');
(new SchemaInstaller($pdo))->install();

$actions = new ActionRegistry();
$actions->register(new SendInvoice());

$catalog = (new Catalog($actions))
    ->event('deal.won', ['en' => 'Deal won', 'uk' => 'Угоду виграно'])
    ->event('invoice.paid', ['en' => 'Invoice paid', 'uk' => 'Рахунок сплачено'])
    ->selector('role', ['en' => 'Role', 'uk' => 'Роль'], [
        ['value' => 'sales', 'label' => ['en' => 'Sales', 'uk' => 'Продажі']],
        ['value' => 'boss', 'label' => ['en' => 'Boss', 'uk' => 'Керівник']],
    ])
    ->selector('team', ['en' => 'Team (one task for all)', 'uk' => 'Команда (одна задача на всіх)'], [['value' => 'support', 'label' => 'Support']], queue: true)
    ->channel('inbox', ['en' => 'In-app', 'uk' => 'У застосунку'])
    ->paths(['subject', 'data.amount', 'data.source', 'last.outcome', 'vars.actor_name']);

$config = new Config(locales: ['en', 'uk'], locale: $locale, defaultAssignee: ['role' => 'boss'], timezone: 'Europe/Kyiv',
    runUrl: static fn (Instance $i) => '/?page=run&id=' . $i->id);
$translator = new Translator();
$store = new PdoStore($pdo);
$tasks = new PdoTaskGateway($pdo);
$schema = new Schema($catalog, $config);
$engine = new Engine($store, $config, $catalog, new DemoDirectory(), $tasks, locker: new FileLocker(sys_get_temp_dir()), translator: $translator);
$definitions = new Definitions($store, $schema, $translator);
$designerConfig = new DesignerConfig($catalog, $config, $translator);
$runMap = new RunMap($store, new Labels($catalog, $config, $translator));
