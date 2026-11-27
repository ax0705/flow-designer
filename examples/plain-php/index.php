<?php

declare(strict_types=1);

// A whole small application on Flow Designer: process list, designer, start a process, my tasks, run view.
// It shows every integration point; a real application adds authentication and permission checks.

use FlowDesigner\Model\Definition;

require __DIR__ . '/bootstrap.php';

// The demo serves the browser bundle itself; in your app copy vendor/ax0705/flow-designer/dist/* to a public folder.
if (preg_match('~^/assets/(flow-designer\.(js|css))$~', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '', $m)) {
    header('Content-Type: ' . ($m[2] === 'js' ? 'application/javascript' : 'text/css'));
    readfile(__DIR__ . '/../../dist/' . $m[1]);
    exit;
}

function e(?string $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function json_reply(array $reply): never
{
    http_response_code((int) ($reply['status'] ?? 200));
    unset($reply['status'], $reply['definition']);
    header('Content-Type: application/json');
    echo json_encode($reply, JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array
{
    return (array) json_decode((string) file_get_contents('php://input'), true);
}

/** CSRF: a token in the session; the designer sends it in X-CSRF-TOKEN (read from <meta name="csrf-token">). */
function csrf_ok(): bool
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_token'] ?? '';

    return is_string($sent) && hash_equals($_SESSION['csrf'] ??= bin2hex(random_bytes(16)), $sent);
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$page = $_GET['page'] ?? 'list';
$key = (string) ($_GET['key'] ?? '');
$t = $translator;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_ok()) {
    http_response_code(419);
    exit('CSRF');
}

// ------------------------------------------------------------------ JSON endpoints of the designer
if ($page === 'save') {
    json_reply($definitions->save(TENANT, $key, body(), me(), USERS[me()]));
}
if ($page === 'publish') {
    $reply = $definitions->publish(TENANT, $key, me(), USERS[me()]);
    if ($reply['status'] === 200) {
        $reply['redirect'] = '/';
    }
    json_reply($reply);
}
if ($page === 'discard') {
    $definitions->discard(TENANT, $key);
    json_reply(['status' => 200, 'redirect' => '/']);
}
if ($page === 'people') {
    $q = mb_strtolower((string) ($_GET['q'] ?? ''));
    $ids = array_filter(explode(',', (string) ($_GET['ids'] ?? '')));
    $people = [];
    foreach (USERS as $id => $name) {
        if (($ids !== [] && in_array($id, $ids, true)) || ($ids === [] && $q !== '' && str_contains(mb_strtolower($name), $q))) {
            $people[] = ['id' => $id, 'name' => $name];
        }
    }
    json_reply(['status' => 200, 'people' => $people]);
}

// ------------------------------------------------------------------ actions with forms
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    switch ($page) {
        case 'create':
            $draft = $definitions->create(TENANT, trim((string) $_POST['name']) ?: 'New process', me(), USERS[me()], locale: $locale);
            header('Location: /?page=design&key=' . $draft->key);
            exit;
        case 'start':
            $instance = $engine->start($key, TENANT, ['type' => 'deal', 'ref' => 'D-' . random_int(100, 999), 'label' => (string) $_POST['label'], 'user' => me()],
                ['amount' => (float) ($_POST['amount'] ?? 0), 'source' => 'manual'], me(), USERS[me()]);
            header('Location: /?page=run&id=' . $instance->id);
            exit;
        case 'event':
            $engine->event(TENANT, (string) $_POST['event'], ['type' => 'deal', 'ref' => (string) $_POST['ref'], 'label' => (string) $_POST['ref'], 'user' => me()],
                ['amount' => (float) ($_POST['amount'] ?? 0)], me(), USERS[me()], eventId: bin2hex(random_bytes(8)));
            header('Location: /?page=tasks');
            exit;
        case 'finish':
            $finished = $tasks->finish(TENANT, (string) $_POST['task'], (string) $_POST['outcome'], me(), USERS[me()], (string) ($_POST['note'] ?? ''),
                mayActForQueue: me() === 'olena');
            if ($finished !== null) {
                $engine->taskFinished($finished);
            }
            header('Location: /?page=tasks');
            exit;
        case 'tick':
            $engine->tick();
            header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '/'));
            exit;
        case 'user':
            $_SESSION['user'] = array_key_exists($_POST['user'] ?? '', USERS) ? $_POST['user'] : 'anna';
            header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '/'));
            exit;
    }
}

// ------------------------------------------------------------------ pages
$csrf = $_SESSION['csrf'];
?><!doctype html>
<html lang="<?= e($locale) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrf) ?>">
    <title>Flow Designer demo</title>
    <link rel="stylesheet" href="/assets/flow-designer.css">
    <style>
        body { font-family: system-ui, sans-serif; margin: 0; background: #f4f5f7; color: #1c1c1c; }
        header { display: flex; gap: 16px; align-items: center; padding: 10px 20px; background: #fff; border-bottom: 1px solid #ddd; flex-wrap: wrap; }
        header a { color: inherit; } main { padding: 20px; max-width: 1500px; margin: 0 auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; } td, th { border-bottom: 1px solid #eee; padding: 8px; text-align: left; }
        form.inline { display: inline-flex; gap: 6px; align-items: center; margin: 0; } .card { background: #fff; padding: 14px; border-radius: 10px; margin-bottom: 16px; }
        input, select, button { font: inherit; padding: 5px 8px; }
    </style>
</head>
<body>
<header>
    <b>Flow Designer demo</b>
    <a href="/">Processes</a> <a href="/?page=tasks">My tasks</a> <a href="/?page=runs">Runs</a>
    <form class="inline" method="post" action="/?page=user"><input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <select name="user" onchange="this.form.submit()" aria-label="User"><?php foreach (USERS as $id => $name): ?><option value="<?= e($id) ?>" <?= me() === $id ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach ?></select></form>
    <a href="?<?= e(http_build_query(['lang' => $locale === 'en' ? 'uk' : 'en'] + $_GET)) ?>"><?= $locale === 'en' ? 'Українською' : 'English' ?></a>
    <form class="inline" method="post" action="/?page=tick"><input type="hidden" name="_token" value="<?= e($csrf) ?>"><button>Run tick (cron)</button></form>
</header>
<main>
<?php if ($page === 'design'):
    $draft = $definitions->openDraft(TENANT, $key, me(), USERS[me()]);
    if ($draft === null) { http_response_code(404); echo 'No such process'; exit; }
    $published = $store->latestPublished(TENANT, $key);
    $cfg = $designerConfig->designer($draft, TENANT, $locale, [
        'save' => '/?page=save&key=' . $key, 'publish' => '/?page=publish&key=' . $key, 'discard' => '/?page=discard&key=' . $key,
        'back' => '/', 'people' => '/?page=people',
    ], publishedVersion: $published?->version);
    ?>
    <div id="flow-designer"></div>
    <script type="application/json" id="flow-designer-config"><?= json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php elseif ($page === 'run' && ($instance = $store->findInstance((string) ($_GET['id'] ?? ''))) !== null && $instance->tenant === TENANT):
    $map = $runMap->build($instance, $locale);
    ?>
    <div class="card"><b><?= e($instance->subjectLabel) ?></b> — <?= e($map['status_label']) ?><?= $instance->result ? ' (' . e($instance->result) . ')' : '' ?>,
        <?= e($t->get('run.progress', ['done' => $map['done'], 'total' => $map['total']], $locale)) ?></div>
    <div id="flow-run"></div>
    <script type="application/json" id="flow-run-config"><?= json_encode($designerConfig->run($instance, $runMap, $locale), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <div class="card"><h3><?= e($t->get('run.log', [], $locale)) ?></h3><table>
        <?php foreach ($map['log'] as $line): ?><tr><td><?= e($line['at']) ?></td><td><?= e($line['node_name']) ?></td><td><?= e($line['line']) ?></td><td><?= e($line['user']) ?></td></tr><?php endforeach ?>
    </table></div>
<?php elseif ($page === 'tasks'): ?>
    <div class="card"><h3>My tasks (<?= e(USERS[me()]) ?>)</h3><table>
        <?php foreach ($tasks->openFor(TENANT, me(), me() === 'olena' ? ['team:support'] : []) as $task): ?>
            <tr><td><b><?= e($task['titles'][$locale] ?? $task['title']) ?></b><br><small><?= e($task['process_name']) ?> · <?= e($task['due_at']) ?></small></td>
                <td><form class="inline" method="post" action="/?page=finish"><input type="hidden" name="_token" value="<?= e($csrf) ?>"><input type="hidden" name="task" value="<?= e($task['id']) ?>">
                    <?php foreach (FlowDesigner\Tasks\PdoTaskGateway::OUTCOMES[$task['kind']] as $outcome): ?><button name="outcome" value="<?= e($outcome) ?>"><?= e($t->get('outcome.' . $outcome, [], $locale)) ?></button><?php endforeach ?>
                </form> <a href="/?page=run&id=<?= e($task['instance_id']) ?>">run</a></td></tr>
        <?php endforeach ?>
    </table></div>
    <div class="card"><h3>Send an event</h3><form class="inline" method="post" action="/?page=event"><input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <select name="event"><?php foreach ($catalog->events() as $ev => $e2): ?><option value="<?= e($ev) ?>"><?= e($ev) ?></option><?php endforeach ?></select>
        <input name="ref" value="D-1" aria-label="Subject"> <input name="amount" value="1500" aria-label="Amount"> <button>Send</button></form></div>
<?php elseif ($page === 'runs'): ?>
    <div class="card"><table><?php foreach ($store->instances(TENANT) as $i): ?>
        <tr><td><a href="/?page=run&id=<?= e($i->id) ?>"><?= e($i->subjectLabel) ?></a></td><td><?= e($i->key) ?> v<?= $i->version ?></td><td><?= e($i->displayStatus()) ?></td><td><?= e($i->result) ?></td></tr>
    <?php endforeach ?></table></div>
<?php else: ?>
    <div class="card"><form class="inline" method="post" action="/?page=create"><input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <input name="name" placeholder="Process name" aria-label="Process name" autocomplete="off"> <button>New process</button></form></div>
    <div class="card"><table>
        <?php foreach ($store->definitions(TENANT) as $d): /** @var Definition $d */ ?>
            <tr><td><b><?= e($designerConfig->labels()->texts()->of($d->name, [], $locale)) ?></b> <small><?= e($d->key) ?></small></td>
                <td><?= $d->status === Definition::DRAFT ? 'draft' : 'v' . $d->version ?> · <?= e($d->triggerEvent() ?? 'manual') ?></td>
                <td><a href="/?page=design&key=<?= e($d->key) ?>">Design</a>
                <?php if ($d->status === Definition::PUBLISHED && $d->isManual()): ?>
                    <form class="inline" method="post" action="/?page=start&key=<?= e($d->key) ?>"><input type="hidden" name="_token" value="<?= e($csrf) ?>">
                        <input name="label" value="Deal with ACME" aria-label="About"> <input name="amount" value="1500" aria-label="Amount"> <button>Start</button></form>
                <?php endif ?></td></tr>
        <?php endforeach ?>
    </table></div>
<?php endif ?>
</main>
<script src="/assets/flow-designer.js"></script>
</body>
</html>
