<?php

declare(strict_types=1);

namespace FlowDesigner\Designer;

use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Model\Definition;
use FlowDesigner\Support\Labels;
use FlowDesigner\Support\Translator;

/**
 * A schema in words: for a process page, a printout, an e-mail or an approval of the process by people
 * who do not open the designer. Everything is translated and ready to show.
 *
 *   $describe = new Describe($catalog, $config, $translator);
 *   $out = $describe->describe($definition, $tenant, 'uk');
 *   echo $describe->text($definition, $tenant, 'uk');          // the same as plain text
 *
 * Result of describe():
 *   name, description
 *   trigger: {event: key|null, label, once: bool}
 *   steps:   [{id, type, kind, type_label, name, reachable,
 *              facts: [{key, label, value, items?: [text], who?: spec, action?: key, process?: key, process_name?: ?text, wait?: bool, mode?: text}],
 *              exits: [{to, to_name, outcomes: [key], labels: [text]}]}]
 *
 * Steps go in the order a run passes them (from the start), the ends last, steps not reachable from the start at the very end.
 * Options of selectors that are not in the Catalog (they are loaded per tenant, e.g. positions) — pass them in $options,
 * the same shape as Catalog::selector(): ['position' => [['value' => 'k7qm', 'label' => 'Manager'], …]].
 */
final class Describe
{
    private Labels $labels;

    public function __construct(private readonly Catalog $catalog, private readonly Config $config, private readonly Translator $translator = new Translator())
    {
        $this->labels = new Labels($catalog, $config, $translator);
    }

    /**
     * @param array<string, list<array{value: string, label: string|array<string, string>}>> $options
     * @return array{name: string, description: string, trigger: array{event: ?string, label: string, once: bool}, steps: list<array<string, mixed>>}
     */
    public function describe(Definition $definition, string $tenant = '', ?string $locale = null, array $options = []): array
    {
        $locale ??= $this->config->locale;
        $t = $this->labels->texts();
        $nodes = $definition->nodes();
        $event = $definition->triggerEvent();
        $processes = [];
        foreach ($this->catalog->processesFor($tenant) as $p) {
            $processes[$p['key']] = $p['label'];
        }
        [$order, $reachable] = self::order($definition);

        $steps = [];
        foreach ($order as $id) {
            $node = $nodes[$id];
            $type = (string) ($node['type'] ?? 'task');
            $kind = $type === 'task' && ($node['kind'] ?? null) === 'approval' ? 'approval' : null;
            $exits = [];
            foreach (self::exits($definition, $id) as $exit) {
                $exits[] = $exit + [
                    'to_name' => $t->of($nodes[$exit['to']]['name'] ?? $exit['to'], [], $locale),
                    'labels' => array_map(fn (string $o) => $this->labels->outcome($o, $locale), $exit['outcomes']),
                ];
            }
            $steps[] = [
                'id' => (string) $id,
                'type' => $type,
                'kind' => $kind,
                'type_label' => $this->tr('designer.types.' . ($kind ?? $type), [], $locale),
                'name' => $t->of($node['name'] ?? $id, [], $locale),
                'reachable' => isset($reachable[$id]),
                'facts' => $this->facts($type, $node, $locale, $options, $processes),
                'exits' => $exits,
            ];
        }

        return [
            'name' => $t->of($definition->name, [], $locale),
            'description' => $definition->description === null ? '' : $t->of($definition->description, [], $locale),
            'trigger' => [
                'event' => $event,
                'label' => $event === null ? $this->tr('describe.manual', [], $locale) : $this->labels->event($event, $locale),
                'once' => $definition->oncePerSubject(),
            ],
            'steps' => $steps,
        ];
    }

    /** The same description as plain text: numbered steps, facts, where each step leads. @param array<string, list<array{value: string, label: string|array<string, string>}>> $options */
    public function text(Definition $definition, string $tenant = '', ?string $locale = null, array $options = []): string
    {
        $locale ??= $this->config->locale;
        $d = $this->describe($definition, $tenant, $locale, $options);
        $lines = [$d['name']];
        if ($d['description'] !== '') {
            $lines[] = $d['description'];
        }
        $lines[] = ($d['trigger']['event'] === null ? $d['trigger']['label'] : $this->tr('describe.trigger', [], $locale) . ': ' . $d['trigger']['label'])
            . ($d['trigger']['once'] ? '. ' . $this->tr('describe.once', [], $locale) : '');
        $numbers = [];
        foreach ($d['steps'] as $i => $step) {
            $numbers[$step['id']] = $i + 1;
        }
        foreach ($d['steps'] as $i => $step) {
            $lines[] = '';
            $lines[] = ($i + 1) . '. ' . $step['type_label'] . ': ' . $step['name'] . ($step['reachable'] ? '' : ' (' . $this->tr('describe.unreachable', [], $locale) . ')');
            foreach ($step['facts'] as $fact) {
                $lines[] = '   ' . $fact['label'] . ': ' . $fact['value'];
                foreach ($fact['items'] ?? [] as $item) {
                    $lines[] = '     - ' . $item;
                }
            }
            foreach ($step['exits'] as $exit) {
                $lines[] = '   → ' . $numbers[$exit['to']] . '. ' . $exit['to_name'] . ($exit['labels'] === [] ? '' : ' (' . implode(', ', $exit['labels']) . ')');
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** "Who" in words: the options of your application, the person the process is about, specific people… @param array<string, mixed> $spec */
    public function who(array $spec, ?string $locale = null, array $options = []): string
    {
        $locale ??= $this->config->locale;
        $t = $this->labels->texts();
        $parts = [];
        foreach ($this->catalog->selectors() as $key => $selector) {
            if (empty($spec[$key])) {
                continue;
            }
            $label = $t->of($selector['label'], [], $locale);
            if ($selector['type'] === 'flag') {
                $parts[] = $label;
                continue;
            }
            $value = (string) $spec[$key];
            $option = $value;
            foreach (array_merge($selector['options'], $options[$key] ?? []) as $o) {
                if ((string) ($o['value'] ?? '') === $value) {
                    $option = $t->of($o['label'] ?? $value, [], $locale);
                    break;
                }
            }
            $parts[] = $this->tr('describe.option', ['label' => $label, 'value' => $option], $locale);
        }
        foreach (['subject', 'actor'] as $flag) {
            if (!empty($spec[$flag])) {
                $parts[] = $this->tr('who.' . $flag, [], $locale);
            }
        }
        if (!empty($spec['users'])) {
            $parts[] = $this->tr('who.users', ['count' => count((array) $spec['users'])], $locale);
        }

        return $parts === [] ? $this->tr('who.nobody', [], $locale) : implode('; ', $parts);
    }

    /** "2 days", "3 hours", "1 day 6 hours", "30 minutes". */
    public function duration(float $hours, ?string $locale = null): string
    {
        $locale ??= $this->config->locale;
        $minutes = (int) round($hours * 60);
        if ($minutes < 60) {
            return $this->translator->choice('describe.minutes', max(1, $minutes), [], $locale);
        }
        $days = intdiv($minutes, 1440);
        $restHours = intdiv($minutes % 1440, 60);
        $restMinutes = $minutes % 60;
        $parts = [];
        if ($days > 0) {
            $parts[] = $this->translator->choice('describe.days', $days, [], $locale);
        }
        if ($restHours > 0) {
            $parts[] = $this->translator->choice('describe.hours', $restHours, [], $locale);
        }
        if ($restMinutes > 0 && $days === 0) {
            $parts[] = $this->translator->choice('describe.minutes', $restMinutes, [], $locale);
        }

        return implode(' ', $parts);
    }

    /**
     * Steps in the order a run passes them: breadth-first from the start, the ends after the rest, unreachable steps last.
     *
     * @return array{0: list<string>, 1: array<string, true>}
     */
    public static function order(Definition $definition): array
    {
        $nodes = $definition->nodes();
        $queue = [];
        foreach ($nodes as $id => $node) {
            if (($node['type'] ?? '') === 'start') {
                $queue[] = (string) $id;
                break;
            }
        }
        $seen = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id]) || !isset($nodes[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($definition->edges() as $edge) {
                if ((string) ($edge['from'] ?? '') === $id) {
                    $queue[] = (string) ($edge['to'] ?? '');
                }
            }
        }
        $passed = array_map('strval', array_keys($seen));
        $isEnd = static fn (string $id) => ($nodes[$id]['type'] ?? '') === 'end';
        $order = array_merge(
            array_values(array_filter($passed, static fn ($id) => !$isEnd($id))),
            array_values(array_filter($passed, $isEnd)),
            array_values(array_diff(array_map('strval', array_keys($nodes)), $passed)),
        );

        return [$order, $seen];
    }

    /**
     * Where a step leads and on which results (several results to the same step — one exit).
     *
     * @return list<array{to: string, outcomes: list<string>}>
     */
    public static function exits(Definition $definition, string $nodeId): array
    {
        $out = [];
        foreach ($definition->edges() as $edge) {
            if ((string) ($edge['from'] ?? '') !== $nodeId || !isset($definition->nodes()[(string) ($edge['to'] ?? '')])) {
                continue;
            }
            $to = (string) $edge['to'];
            $out[$to] ??= ['to' => $to, 'outcomes' => []];
            $on = (string) ($edge['on'] ?? '');
            if ($on !== '' && $on !== '*' && !in_array($on, $out[$to]['outcomes'], true)) {
                $out[$to]['outcomes'][] = $on;
            }
        }

        return array_values($out);
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $node
     * @param array<string, string> $processes
     * @return list<array<string, mixed>>
     */
    private function facts(string $type, array $node, string $locale, array $options, array $processes): array
    {
        $t = $this->labels->texts();
        $f = [];
        $fact = function (string $key, string $value, array $extra = []) use (&$f, $locale): void {
            $f[] = ['key' => $key, 'label' => $this->tr('describe.' . $key, [], $locale), 'value' => $value] + $extra;
        };
        $events = fn (array $map) => implode('; ', array_map(fn ($e) => $this->labels->event((string) $e, $locale), array_keys($map)));

        switch ($type) {
            case 'task':
                $assignee = (array) ($node['assignee'] ?? []);
                $fact('who', $this->who($assignee, $locale, $options), ['who' => $assignee]);
                if (!empty($node['fallback'])) {
                    $fact('fallback', $this->who((array) $node['fallback'], $locale, $options), ['who' => (array) $node['fallback']]);
                }
                if ((float) ($node['due_hours'] ?? 0) > 0) {
                    $fact('due', $this->duration((float) $node['due_hours'], $locale));
                }
                if ((float) ($node['escalate']['after_hours'] ?? 0) > 0) {
                    $to = (array) ($node['escalate']['to'] ?? []);
                    $fact('escalate', $this->who($to, $locale, $options) . ' — '
                        . $this->tr('describe.after', ['time' => $this->duration((float) $node['escalate']['after_hours'], $locale)], $locale), ['who' => $to]);
                }
                if (!empty($node['close_on'])) {
                    $fact('close_on', $events((array) $node['close_on']));
                }
                if (!empty($node['checklist'])) {
                    $items = array_map(fn ($i) => $t->of($i, [], $locale), array_values((array) $node['checklist']));
                    $fact('checklist', $this->translator->choice('describe.items', count($items), [], $locale), ['items' => $items]);
                }
                break;
            case 'wait':
                $fact('wait_for', $events((array) ($node['events'] ?? [])));
                if ((float) ($node['timeout_hours'] ?? 0) > 0) {
                    $fact('timeout', $this->duration((float) $node['timeout_hours'], $locale));
                }
                break;
            case 'timer':
                $hours = (float) ($node['hours'] ?? 0) + (float) ($node['days'] ?? 0) * 24 + (float) ($node['minutes'] ?? 0) / 60;
                $fact('duration', $this->duration($hours > 0 ? $hours : 1, $locale));
                break;
            case 'condition':
                foreach ((array) ($node['rules'] ?? []) as $rule) {
                    $if = (array) ($rule['if'] ?? []);
                    $op = (string) ($if[1] ?? '');
                    $value = $if[2] ?? null;
                    $value = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
                    $test = trim((string) ($if[0] ?? '') . ' ' . $this->tr('designer.operators.' . $op, [], $locale)
                        . (in_array($op, ['empty', 'not_empty'], true) ? '' : ' ' . $value));
                    $fact('rule', $test . ' → ' . $this->labels->outcome((string) ($rule['then'] ?? ''), $locale));
                }
                $fact('else', $this->labels->outcome((string) ($node['else'] ?? 'else'), $locale));
                break;
            case 'notify':
                $to = (array) ($node['to'] ?? []);
                $fact('to', $this->who($to, $locale, $options), ['who' => $to]);
                $channels = $this->catalog->channels();
                $fact('channels', implode(', ', array_map(fn ($c) => isset($channels[$c]) ? $t->of($channels[$c], [], $locale) : (string) $c, (array) ($node['channels'] ?? []))));
                break;
            case 'action':
                $key = (string) ($node['action'] ?? '');
                $action = $key === '' ? null : $this->catalog->actions()->get($key);
                try {
                    $title = $action === null ? '' : (string) ($action->describe($locale)['title'] ?? '');
                } catch (\Throwable) {
                    $title = '';
                }
                $fact('action', $title !== '' ? $title : ($key !== '' ? $key : '—'), ['action' => $key]);
                $retries = $this->tr('describe.retries', ['count' => (int) ($node['retries'] ?? 3)], $locale);
                $fallback = (array) ($node['fallback'] ?? $this->config->defaultAssignee);
                $fact('action_fail', $retries . ' · ' . (($node['on_fail'] ?? 'task') === 'line'
                    ? $this->tr('describe.fail_line', ['outcome' => $this->labels->outcome('failed', $locale)], $locale)
                    : $this->tr('describe.fail_task', ['who' => $this->who($fallback, $locale, $options)], $locale)));
                break;
            case 'subprocess':
                $key = (string) ($node['process'] ?? '');
                $wait = ($node['wait'] ?? true) !== false;
                $mode = $this->tr($wait ? 'describe.wait' : 'describe.nowait', [], $locale);
                $fact('subprocess', ($processes[$key] ?? ($key !== '' ? $key : '—')) . ' · ' . $mode,
                    ['process' => $key, 'process_name' => $processes[$key] ?? null, 'wait' => $wait, 'mode' => $mode]);
                break;
            case 'parallel':
            case 'join':
                $f[] = ['key' => $type, 'label' => $this->tr('describe.how', [], $locale), 'value' => $this->tr('designer.about.' . $type, [], $locale)];
                break;
            case 'end':
                $fact('result', $this->labels->outcome((string) ($node['result'] ?? 'done'), $locale));
                break;
        }

        return $f;
    }

    /** @param array<string, string|int|float> $replace */
    private function tr(string $key, array $replace, string $locale): string
    {
        return $this->translator->get($key, $replace, $locale);
    }
}
