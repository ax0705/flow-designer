<?php

declare(strict_types=1);

namespace FlowDesigner\Run;

use FlowDesigner\Contracts\Store;
use FlowDesigner\Engine;
use FlowDesigner\Model\Definition;
use FlowDesigner\Model\Instance;
use FlowDesigner\Model\Step;
use FlowDesigner\Support\Labels;

/**
 * A running process as a picture: the state of each step, the lines it really went along, what is happening now.
 * The server computes it, the run view (FlowDesigner.mountRun) only draws it.
 *
 *   $map = (new RunMap($store, $labels))->build($instance);
 *
 * Result:
 *   nodes:     {nodeId: {state: todo|active|done|cancelled|failed, line: "since 12.03 10:15 · tasks: 2", escalated: bool}}
 *   traversed: [edge index, …]     labels: {edge index: "approved"}
 *   current:   [{node, name, type, kind, line, escalated, child, retry, error}]
 *   done, total
 *   log:       [{at, type, node, line, user}]   (when $withLog)
 */
final class RunMap
{
    private const OUTCOME_TYPES = ['task', 'wait', 'condition', 'subprocess', 'action', 'end'];

    public function __construct(private readonly Store $store, private readonly Labels $labels)
    {
    }

    /** @return array<string, mixed> */
    public function build(Instance $instance, ?string $locale = null, bool $withLog = true): array
    {
        $definition = $this->store->definitionById($instance->definitionId);
        $steps = $this->store->steps($instance->id);
        $out = self::compute($definition, $steps, $this->labels, $locale);
        $out['graph'] = $definition?->graph ?? ['nodes' => [], 'edges' => []];
        $out['status'] = $instance->displayStatus();
        $out['status_label'] = $this->labels->status($instance->displayStatus(), $locale);
        $out['result'] = $instance->result;
        if ($withLog) {
            $out['log'] = array_map(fn ($e) => [
                'at' => $this->labels->date($e->createdAt), 'type' => $e->type, 'node' => $e->node,
                'node_name' => $e->node !== null && $definition !== null ? $this->labels->texts()->of($definition->node($e->node)['name'] ?? $e->node, [], $locale) : null,
                'line' => $this->labels->logLine($e, $locale), 'user' => $e->userName,
            ], $this->store->log($instance->id));
        }

        return $out;
    }

    /**
     * @param list<Step> $steps
     * @return array{nodes: array<string, array{state: string, line: string, escalated: bool}>, traversed: list<int>, labels: array<int, string>, current: list<array<string, mixed>>, done: int, total: int}
     */
    public static function compute(?Definition $definition, array $steps, Labels $labels, ?string $locale = null): array
    {
        $nodes = $definition?->nodes() ?? [];
        $edges = $definition?->edges() ?? [];
        $t = $labels->texts();
        $byNode = [];
        foreach ($steps as $step) {
            $byNode[$step->node][] = $step;
        }

        $states = [];
        $current = [];
        foreach ($nodes as $id => $node) {
            $mine = $byNode[$id] ?? [];
            $last = $mine === [] ? null : $mine[count($mine) - 1];
            $active = null;
            foreach ($mine as $s) {
                if ($s->isActive()) {
                    $active = $s;
                    break;
                }
            }
            $state = match (true) {
                $mine === [] => 'todo',
                $active !== null => 'active',
                default => $last->status,
            };
            $parts = [];
            if ($active !== null) {
                $parts[] = $t->trans('run.since', ['when' => $labels->date($active->startedAt)], $locale);
                if ($active->tasks !== []) {
                    $parts[] = $t->trans('run.tasks', ['count' => count($active->tasks)], $locale);
                }
                if ($active->type === 'action') {
                    if (($active->data['mode'] ?? null) === 'people') {
                        $parts[] = $t->trans('run.waiting_people', [], $locale);
                    } elseif ((int) ($active->data['attempts'] ?? 0) > 0 && $active->wakeAt !== null) {
                        $parts[] = $t->trans('run.next_try', ['attempt' => (int) $active->data['attempts'] + 1, 'when' => $labels->date($active->wakeAt)], $locale);
                    }
                } elseif ($active->wakeAt !== null) {
                    $parts[] = $t->trans('run.until', ['when' => $labels->date($active->wakeAt)], $locale);
                }
                $current[] = [
                    'node' => (string) $id, 'name' => $t->of($node['name'] ?? $id, [], $locale), 'type' => (string) ($node['type'] ?? $active->type),
                    'kind' => ($node['kind'] ?? null) === 'approval' ? 'approval' : null, 'line' => implode(' · ', $parts),
                    'escalated' => $active->escalatedAt !== null,
                    'child' => $active->type === 'subprocess' ? ($active->data['child'] ?? null) : null,
                    'retry' => $active->type === 'action',
                    'error' => $active->type === 'action' ? ($active->data['last_error'] ?? null) : null,
                ];
            } elseif ($last !== null) {
                $parts[] = $labels->date($last->finishedAt ?? $last->startedAt);
                if ($last->outcome !== null && $last->outcome !== '' && in_array($node['type'] ?? '', self::OUTCOME_TYPES, true)) {
                    $parts[] = $labels->outcome($last->outcome, $locale);
                }
            } else {
                $parts[] = $t->trans('run.todo', [], $locale);
            }
            if (count($mine) > 1) {
                $parts[] = $t->trans('run.visits', ['count' => count($mine)], $locale);
            }
            $escalated = false;
            foreach ($mine as $s) {
                $escalated = $escalated || $s->escalatedAt !== null;
            }
            $states[(string) $id] = [
                'state' => $state,
                'line' => implode(' · ', array_filter($parts, static fn ($p) => $p !== '')),
                'escalated' => $escalated,
            ];
        }

        // A line is traversed when its source step finished with a result that chooses it, and the target step was reached.
        $traversed = [];
        $edgeLabels = [];
        foreach ($edges as $i => $edge) {
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if (!empty($edge['on']) && $edge['on'] !== '*') {
                $edgeLabels[$i] = $labels->outcome((string) $edge['on'], $locale);
            }
            if (!isset($byNode[$to])) {
                continue;
            }
            $type = (string) ($nodes[$from]['type'] ?? '');
            $outcomes = [];
            foreach ($byNode[$from] ?? [] as $s) {
                if ($s->status === Step::DONE) {
                    $outcomes[in_array($type, ['task', 'wait', 'condition', 'subprocess', 'action'], true) ? (string) $s->outcome : 'done'] = true;
                }
            }
            foreach (array_keys($outcomes) as $outcome) {
                $chosen = array_keys(Engine::chosenEdges($edges, $from, (string) $outcome));
                if (in_array($i, array_map('intval', $chosen), true)) {
                    $traversed[] = (int) $i;
                    break;
                }
            }
        }

        $done = count(array_filter($states, static fn (array $s) => $s['state'] === 'done'));

        return ['nodes' => $states, 'traversed' => $traversed, 'labels' => $edgeLabels, 'current' => $current, 'done' => $done, 'total' => count($nodes)];
    }
}
