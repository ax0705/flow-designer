<?php

declare(strict_types=1);

namespace FlowDesigner;

/**
 * The schema (graph) format: cleaning what the designer sends and checking it before publishing.
 *
 *   $schema = new Schema($catalog, $config);
 *   $graph = $schema->normalize($fromBrowser);            // drops unknown fields, strips tags, clamps numbers
 *   ['errors' => $errors, 'warnings' => $warnings] = $schema->check($graph);   // errors block publishing
 *
 * Node types: start, end, task (kind task|approval), notify, action, subprocess, condition, parallel, join, wait, timer.
 * Full description: docs/en/schema.md.
 */
final class Schema
{
    public const TYPES = ['start', 'task', 'wait', 'timer', 'condition', 'parallel', 'join', 'notify', 'subprocess', 'action', 'end'];
    public const ON_FAIL = ['task', 'line'];
    public const PROCESS_KEY = '/^[a-z0-9_]{2,64}$/';
    public const ID = '/^[a-z][a-z0-9_]{0,40}$/';
    public const OUTCOME = '/^[a-z][a-z0-9_]{0,31}$/';
    public const USER = '/^[A-Za-z0-9_.:@-]{1,64}$/';
    public const RESERVED_WHO = ['actor', 'subject', 'users'];

    public function __construct(private readonly Catalog $catalog = new Catalog(), private readonly Config $config = new Config())
    {
    }

    public function catalog(): Catalog
    {
        return $this->catalog;
    }

    public function config(): Config
    {
        return $this->config;
    }

    /**
     * @param array<string, mixed> $graph
     * @return array{nodes: array<string, array<string, mixed>>, edges: list<array{from: string, to: string, on?: string}>}
     */
    public function normalize(array $graph): array
    {
        $nodes = [];
        foreach (array_slice((array) ($graph['nodes'] ?? []), 0, $this->config->maxNodes, true) as $id => $node) {
            $id = (string) $id;
            if (!preg_match(self::ID, $id) || !is_array($node) || !in_array($node['type'] ?? null, self::TYPES, true)) {
                continue;
            }
            $nodes[$id] = $this->node((string) $node['type'], $node);
        }
        $edges = [];
        $seen = [];
        foreach (array_slice(array_values((array) ($graph['edges'] ?? [])), 0, $this->config->maxEdges) as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if (!isset($nodes[$from], $nodes[$to]) || $from === $to) {
                continue;
            }
            $on = is_string($edge['on'] ?? null) && preg_match(self::OUTCOME, $edge['on']) ? $edge['on'] : null;
            $sig = $from . '>' . $to . '>' . ($on ?? '');
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            $edges[] = $on === null ? ['from' => $from, 'to' => $to] : ['from' => $from, 'to' => $to, 'on' => $on];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /** @param array<string, mixed> $trigger @return array{event: string, once_per_subject: bool} */
    public function trigger(array $trigger): array
    {
        $event = (string) ($trigger['event'] ?? 'manual');

        return [
            'event' => $event === 'manual' || $this->catalog->knowsEvent($event) ? $event : 'manual',
            'once_per_subject' => (bool) ($trigger['once_per_subject'] ?? false),
        ];
    }

    /**
     * What blocks publishing (errors) and what deserves attention (warnings). Each problem: ['code' => …, 'node' => id|null].
     * Texts for the codes: translations "designer.problems.<code>".
     *
     * @param array<string, mixed> $graph A normalized graph
     * @param string|null $self Key of this process (a subprocess step may not start the process itself)
     * @param list<string>|null $known Keys of processes a subprocess step may start (null — do not check)
     * @return array{errors: list<array{code: string, node: ?string}>, warnings: list<array{code: string, node: ?string}>}
     */
    public function check(array $graph, ?string $self = null, ?array $known = null, string $tenant = ''): array
    {
        $errors = [];
        $warnings = [];
        $nodes = (array) ($graph['nodes'] ?? []);
        $edges = (array) ($graph['edges'] ?? []);
        $starts = array_keys(array_filter($nodes, static fn ($n) => ($n['type'] ?? '') === 'start'));
        if (count($starts) !== 1) {
            $errors[] = ['code' => count($starts) === 0 ? 'no_start' : 'many_starts', 'node' => isset($starts[1]) ? (string) $starts[1] : null];
        }
        if (array_filter($nodes, static fn ($n) => ($n['type'] ?? '') === 'end') === []) {
            $errors[] = ['code' => 'no_end', 'node' => null];
        }
        $out = [];
        $in = [];
        foreach ($edges as $e) {
            $out[$e['from']][] = $e;
            $in[$e['to']][] = $e;
        }
        foreach ($nodes as $id => $node) {
            $id = (string) $id;
            $type = (string) ($node['type'] ?? '');
            if ($type === 'start' && isset($in[$id])) {
                $errors[] = ['code' => 'into_start', 'node' => $id];
            }
            if ($type === 'end' && isset($out[$id])) {
                $errors[] = ['code' => 'from_end', 'node' => $id];
            }
            if ($type !== 'end' && !isset($out[$id])) {
                $warnings[] = ['code' => 'dead_end', 'node' => $id];
            }
            if ($type === 'task' && (array) ($node['assignee'] ?? []) === []) {
                $errors[] = ['code' => 'task_no_assignee', 'node' => $id];
            }
            if (in_array($type, ['task', 'notify'], true) && self::isBlank($node['title'] ?? null)) {
                $errors[] = ['code' => 'no_title', 'node' => $id];
            }
            if ($type === 'notify' && (array) ($node['to'] ?? []) === []) {
                $errors[] = ['code' => 'notify_no_to', 'node' => $id];
            }
            if ($type === 'wait' && ($node['events'] ?? []) === [] && (float) ($node['timeout_hours'] ?? 0) <= 0) {
                $errors[] = ['code' => 'wait_nothing', 'node' => $id];
            }
            if ($type === 'action') {
                $action = $this->catalog->actions()->get((string) ($node['action'] ?? ''));
                if (($node['action'] ?? '') === '') {
                    $errors[] = ['code' => 'action_no_action', 'node' => $id];
                } elseif ($action === null) {
                    $errors[] = ['code' => 'action_unknown', 'node' => $id];
                } else {
                    foreach ($action->params($tenant, $this->config->locale) as $param) {
                        $value = $node['params'][$param['name']] ?? null;
                        if (!empty($param['required']) && ($value === null || $value === '')) {
                            $errors[] = ['code' => 'action_param_missing', 'node' => $id];
                            break;
                        }
                    }
                }
            }
            if ($type === 'subprocess') {
                $key = (string) ($node['process'] ?? '');
                if ($key === '') {
                    $errors[] = ['code' => 'subprocess_no_process', 'node' => $id];
                } elseif ($key === $self) {
                    $errors[] = ['code' => 'subprocess_self', 'node' => $id];
                } elseif ($known !== null && !in_array($key, $known, true)) {
                    $errors[] = ['code' => 'subprocess_unknown', 'node' => $id];
                }
            }
            if ($type === 'join' && count($in[$id] ?? []) < 2) {
                $warnings[] = ['code' => 'join_single', 'node' => $id];
            }
            if ($type === 'parallel' && count($out[$id] ?? []) < 2) {
                $warnings[] = ['code' => 'parallel_single', 'node' => $id];
            }
            if ($type !== 'parallel') {
                $byOutcome = [];
                foreach ($out[$id] ?? [] as $e) {
                    $byOutcome[$e['on'] ?? '*'][] = $e;
                }
                foreach ($byOutcome as $list) {
                    if (count($list) > 1) {
                        $errors[] = ['code' => 'same_outcome_twice', 'node' => $id];
                        break;
                    }
                }
            }
        }
        if (count($starts) === 1) {
            $seen = [];
            $queue = [(string) $starts[0]];
            while ($queue !== []) {
                $id = array_shift($queue);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                foreach ($out[$id] ?? [] as $e) {
                    $queue[] = (string) $e['to'];
                }
            }
            foreach (array_keys($nodes) as $id) {
                if (!isset($seen[(string) $id])) {
                    $errors[] = ['code' => 'unreachable', 'node' => (string) $id];
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Outcomes of a node that lines can follow ("on"). A line without "on" means "otherwise".
     *
     * @param array<string, mixed> $node
     * @param list<string>|null $childResults Results of the "end" nodes of the subprocess (for subprocess nodes)
     * @return list<string>
     */
    public function outcomes(array $node, ?array $childResults = null): array
    {
        return match ($node['type'] ?? '') {
            'task' => array_values(array_unique(array_merge(($node['kind'] ?? 'task') === 'approval'
                ? ['approved', 'returned', 'rejected', 'cancelled'] : ['done', 'cancelled'], array_values((array) ($node['close_on'] ?? []))))),
            'wait' => array_values(array_unique(array_merge(array_values((array) ($node['events'] ?? [])), (float) ($node['timeout_hours'] ?? 0) > 0 ? ['timeout'] : []))),
            'condition' => array_values(array_unique(array_merge(array_map(static fn ($r) => (string) $r['then'], (array) ($node['rules'] ?? [])), [(string) ($node['else'] ?? 'else')]))),
            'subprocess' => ($node['wait'] ?? true) === false ? ['launched'] : array_values(array_unique([...($childResults ?? ['done']), 'cancelled', 'failed'])),
            'action' => array_values(array_unique([...$this->catalog->actions()->outcomes((string) ($node['action'] ?? ''), $this->config->locale), 'failed'])),
            default => [],
        };
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $n @return array<string, mixed> */
    private function node(string $type, array $n): array
    {
        $out = ['type' => $type, 'name' => $this->text($n['name'] ?? '', 120)];
        if (isset($n['ui']) && is_array($n['ui'])) {
            $out['ui'] = ['x' => (int) max(-20000, min(20000, (float) ($n['ui']['x'] ?? 0))), 'y' => (int) max(-20000, min(20000, (float) ($n['ui']['y'] ?? 0)))];
        }
        switch ($type) {
            case 'task':
                $out += [
                    'kind' => ($n['kind'] ?? '') === 'approval' ? 'approval' : 'task',
                    'title' => $this->text($n['title'] ?? '', 255),
                    'description' => $this->text($n['description'] ?? '', 4000),
                    'assignee' => $this->who((array) ($n['assignee'] ?? [])),
                    'priority' => max(1, min(4, (int) ($n['priority'] ?? 2))),
                    'due_hours' => self::hours($n['due_hours'] ?? 0),
                ];
                $fallback = $this->who((array) ($n['fallback'] ?? []));
                if ($fallback !== []) {
                    $out['fallback'] = $fallback;
                }
                $url = self::url($n['url'] ?? null);
                if ($url !== null) {
                    $out['url'] = $url;
                }
                $checklist = [];
                foreach (array_slice((array) ($n['checklist'] ?? []), 0, 30) as $item) {
                    $text = $this->text($item, 200);
                    if (!self::isBlank($text)) {
                        $checklist[] = $text;
                    }
                }
                if ($checklist !== []) {
                    $out['checklist'] = $checklist;
                }
                $after = self::hours($n['escalate']['after_hours'] ?? 0);
                $to = $this->who((array) ($n['escalate']['to'] ?? []));
                if ($after > 0 && $to !== []) {
                    $out['escalate'] = ['after_hours' => $after, 'to' => $to];
                }
                $close = $this->eventMap((array) ($n['close_on'] ?? []));
                if ($close !== []) {
                    $out['close_on'] = $close;
                }
                break;
            case 'wait':
                $out['events'] = $this->eventMap((array) ($n['events'] ?? []));
                $out['timeout_hours'] = self::hours($n['timeout_hours'] ?? 0);
                break;
            case 'timer':
                $out['hours'] = self::hours($n['hours'] ?? 0);
                $out['days'] = max(0, min(365, (int) ($n['days'] ?? 0)));
                if ($out['hours'] <= 0 && $out['days'] <= 0) {
                    $out['hours'] = 1;
                }
                break;
            case 'condition':
                $rules = [];
                foreach (array_slice((array) ($n['rules'] ?? []), 0, 12) as $rule) {
                    $if = (array) ($rule['if'] ?? []);
                    $path = (string) ($if[0] ?? '');
                    $op = (string) ($if[1] ?? '');
                    $then = (string) ($rule['then'] ?? '');
                    if (!preg_match(Conditions::PATH, $path) || !in_array($op, Conditions::OPERATORS, true) || !preg_match(self::OUTCOME, $then)) {
                        continue;
                    }
                    $value = $if[2] ?? null;
                    $value = in_array($op, ['in', 'not_in'], true)
                        ? array_slice(array_values(array_filter(array_map(static fn ($v) => mb_substr(trim((string) $v), 0, 100), is_array($value) ? $value : explode(',', (string) $value)), static fn ($v) => $v !== '')), 0, 30)
                        : (is_scalar($value) ? mb_substr(trim((string) $value), 0, 200) : null);
                    $rules[] = ['if' => [$path, $op, $value], 'then' => $then];
                }
                $out['rules'] = $rules;
                $out['else'] = is_string($n['else'] ?? null) && preg_match(self::OUTCOME, $n['else']) ? $n['else'] : 'else';
                break;
            case 'notify':
                $channels = array_keys($this->catalog->channels());
                $out += [
                    'to' => $this->who((array) ($n['to'] ?? [])),
                    'title' => $this->text($n['title'] ?? '', 200),
                    'body' => $this->text($n['body'] ?? '', 2000),
                    'channels' => array_values(array_intersect($channels, (array) ($n['channels'] ?? [$channels[0] ?? 'inbox']))) ?: [$channels[0] ?? 'inbox'],
                ];
                $url = self::url($n['url'] ?? null);
                if ($url !== null) {
                    $out['url'] = $url;
                }
                break;
            case 'action':
                $out['action'] = is_string($n['action'] ?? null) && preg_match(Actions\ActionRegistry::KEY, $n['action']) ? $n['action'] : '';
                $params = [];
                foreach (array_slice((array) ($n['params'] ?? []), 0, 20, true) as $name => $value) {
                    if (is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name) && (is_scalar($value) || $value === null)) {
                        $params[$name] = is_string($value) ? mb_substr(trim(strip_tags($value)), 0, 2000) : $value;
                    }
                }
                $out['params'] = $params;
                $out['retries'] = max(0, min(10, (int) ($n['retries'] ?? 3)));
                $out['retry_minutes'] = max(1, min(1440, (int) ($n['retry_minutes'] ?? 5)));
                $out['on_fail'] = in_array($n['on_fail'] ?? 'task', self::ON_FAIL, true) ? (string) ($n['on_fail'] ?? 'task') : 'task';
                $fallback = $this->who((array) ($n['fallback'] ?? []));
                if ($fallback !== []) {
                    $out['fallback'] = $fallback;
                }
                break;
            case 'subprocess':
                $out['process'] = is_string($n['process'] ?? null) && preg_match(self::PROCESS_KEY, $n['process']) ? $n['process'] : '';
                $out['wait'] = ($n['wait'] ?? true) !== false;
                break;
            case 'end':
                $out['result'] = is_string($n['result'] ?? null) && preg_match(self::OUTCOME, $n['result']) ? $n['result'] : 'done';
                break;
        }

        return $out;
    }

    /**
     * "Who": built-in keys actor (who acted last), subject (the person the process is about), users (ids),
     * plus the selectors declared in the Catalog.
     *
     * @param array<string, mixed> $w
     * @return array<string, mixed>
     */
    public function who(array $w): array
    {
        $out = [];
        foreach ($this->catalog->selectors() as $key => $selector) {
            if (!array_key_exists($key, $w)) {
                continue;
            }
            $value = $w[$key];
            if ($selector['type'] === 'flag') {
                if (!empty($value)) {
                    $out[$key] = true;
                }
            } elseif (is_scalar($value) && trim((string) $value) !== '') {
                $out[$key] = mb_substr(trim(strip_tags((string) $value)), 0, 64);
            }
        }
        foreach (['subject', 'actor'] as $flag) {
            if (!empty($w[$flag])) {
                $out[$flag] = true;
            }
        }
        $users = [];
        foreach ((array) ($w['users'] ?? []) as $id) {
            $id = is_scalar($id) ? trim((string) $id) : '';
            if ($id !== '' && $id !== '0' && preg_match(self::USER, $id)) {
                $users[] = $id;
            }
        }
        $users = array_slice(array_values(array_unique($users)), 0, 20);
        if ($users !== []) {
            $out['users'] = $users;
        }

        return $out;
    }

    /** {event: outcome} — only events known to the Catalog. @param array<string, mixed> $map @return array<string, string> */
    private function eventMap(array $map): array
    {
        $out = [];
        foreach (array_slice($map, 0, 12, true) as $event => $outcome) {
            if (is_string($event) && $this->catalog->knowsEvent($event) && is_string($outcome) && preg_match(self::OUTCOME, $outcome)) {
                $out[$event] = $outcome;
            }
        }

        return $out;
    }

    private static function hours(mixed $value): float
    {
        return round(max(0, min(8760, (float) $value)), 2);
    }

    /** https://…, a relative path or {data.field}. */
    private static function url(mixed $value): ?string
    {
        $url = trim((string) $value);
        if ($url === '' || mb_strlen($url) > 500) {
            return null;
        }

        if (preg_match('/^\{(data|last|vars)\.[a-z0-9_.]+\}$/i', $url)) {
            return $url;   // checked again after filling (Engine)
        }

        return Support\Urls::safe((string) preg_replace('/\{[a-z_]+(?:\.[a-z0-9_]+)*\}/i', 'x', $url)) ? $url : null;
    }

    /** A text: string or {locale: text}; tags stripped, cut to $max. @return string|array<string, string> */
    private function text(mixed $value, int $max): string|array
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $locale => $text) {
                if (in_array($locale, $this->config->locales, true) && is_scalar($text)) {
                    $clean = mb_substr(trim(strip_tags((string) $text)), 0, $max);
                    if ($clean !== '') {
                        $out[$locale] = $clean;
                    }
                }
            }

            return $out;
        }

        return mb_substr(trim(strip_tags(is_scalar($value) ? (string) $value : '')), 0, $max);
    }

    private static function isBlank(mixed $text): bool
    {
        return is_array($text) ? $text === [] : trim((string) $text) === '';
    }
}
