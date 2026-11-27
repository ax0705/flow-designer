// A running process as a picture: the same step cards as in the designer, view only — the state of each step
// (passed / now / ahead / error / closed) and the lines the process really went along. The server computes it (FlowDesigner\Run\RunMap).
import React from 'react';
import { ReactFlow, Background, Controls, MarkerType, Handle, Position, type Node, type Edge, type NodeProps, type ReactFlowInstance } from '@xyflow/react';
import type { Graph, PNode, RunConfig, RunState } from './types';
import { textOf, tr } from './util';
import { kindOf, layout } from './graph';
import { Icon } from './icons';

type RunCardData = { node: PNode; state: RunState; line: string; escalated: boolean };

const MARK: Record<RunState, string> = { done: '✓', active: '●', todo: '', failed: '!', cancelled: '–' };

function RunCard({ data }: NodeProps<Node<RunCardData>>) {
    const n = data.node;
    const k = kindOf(n);
    const round = n.type === 'start' || n.type === 'end';
    const diamond = ['condition', 'parallel', 'join'].includes(n.type);
    const label = tr('step_status.' + data.state);
    return (
        <div className={'fd-node fd-k-' + k + ' fd-run-' + data.state + (round ? ' is-round' : '') + (diamond ? ' is-gate' : '') + (data.escalated ? ' is-escalated' : '')}
            title={label + (data.line ? ' · ' + data.line : '')}>
            {n.type !== 'start' && <Handle type="target" position={Position.Top} isConnectable={false} />}
            <span className="fd-node__tile"><Icon name={k} /></span>
            <span className="fd-node__text">
                <b>{textOf(n.name) || tr('designer.types.' + k)}</b>
                <i>{data.line || label}</i>
            </span>
            {MARK[data.state] && <span className="fd-run-mark" aria-label={label}>{MARK[data.state]}</span>}
            {n.type !== 'end' && <Handle type="source" position={Position.Bottom} isConnectable={false} />}
        </div>
    );
}

const nodeTypes = { run: RunCard };

export default function RunView({ cfg }: { cfg: RunConfig }) {
    const map = cfg.map;
    const running = map.status === 'running' || map.status === 'paused';
    const graph = React.useMemo<Graph>(() => {
        const g: Graph = { nodes: cfg.graph?.nodes ?? {}, edges: cfg.graph?.edges ?? [] };
        // A schema without positions (written in code) — arrange it in layers, like the "Arrange steps" button.
        return Object.values(g.nodes).some((n) => !n.ui) ? layout(g) : g;
    }, [cfg]);

    const nodes = React.useMemo<Node<RunCardData>[]>(() => Object.entries(graph.nodes).map(([id, n]) => {
        const s = map.nodes[id] ?? { state: 'todo' as RunState, line: '', escalated: false };
        return { id, type: 'run', position: { x: n.ui?.x ?? 0, y: n.ui?.y ?? 0 }, draggable: false, selectable: false, data: { node: n, ...s } };
    }), [graph, cfg]);

    const edges = React.useMemo<Edge[]>(() => graph.edges.map((e, i) => {
        const done = map.traversed.includes(i);
        // The line into a step that is running now is "live" (animated), other passed lines are solid, future ones dashed.
        const live = done && running && map.nodes[e.to]?.state === 'active';
        return {
            id: 'e' + i, source: e.from, target: e.to, label: map.labels[String(i)], animated: live,
            markerEnd: { type: MarkerType.ArrowClosed }, className: 'fd-edge ' + (done ? 'fd-run-edge--done' : 'fd-run-edge--todo'),
            focusable: false, selectable: false,
        };
    }), [graph, cfg]);

    // A big schema at full size is unreadable — then zoom in where the process is now (or the last passed step).
    const focus = React.useCallback(async (flow: ReactFlowInstance<Node<RunCardData>, Edge>) => {
        await flow.fitView({ padding: 0.15, maxZoom: 1.1 });
        if (flow.getZoom() >= 0.65) return;
        const ids = Object.keys(graph.nodes);
        const target = ids.filter((id) => map.nodes[id]?.state === 'active');
        const pick = target.length ? target : ids.filter((id) => ['done', 'failed'].includes(map.nodes[id]?.state ?? '')).slice(-1);
        const pts = pick.map((id) => graph.nodes[id].ui ?? { x: 0, y: 0 });
        if (!pts.length) return;
        const x = pts.reduce((a, p) => a + p.x, 0) / pts.length + 105;
        const y = pts.reduce((a, p) => a + p.y, 0) / pts.length + 29;
        await flow.setCenter(x, y + 120, { zoom: 0.9 });
    }, [graph, cfg]);

    return (
        <div className="fd fd--run" role="img" aria-label={tr('run.map_label')}>
            <div className="fd-stage">
                <ReactFlow nodes={nodes} edges={edges} nodeTypes={nodeTypes} onInit={focus}
                    nodesDraggable={false} nodesConnectable={false} elementsSelectable={false} edgesFocusable={false} nodesFocusable={false}
                    proOptions={{ hideAttribution: true }} minZoom={0.2}>
                    <Background gap={20} size={1} />
                    <Controls showInteractive={false} />
                </ReactFlow>
                <div className="fd-run-legend" aria-hidden="true">
                    {(['done', 'active', 'todo', 'failed'] as RunState[]).map((s) => (
                        <span key={s} className={'fd-run-legend__i fd-run-legend--' + s}><i />{tr('step_status.' + s)}</span>
                    ))}
                    <span className="fd-run-legend__i">{tr('run.progress', { done: map.done, total: map.total })}</span>
                </div>
            </div>
        </div>
    );
}
