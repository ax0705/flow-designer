// The process designer: palette of steps, canvas (xyflow), properties of a step or a line, schema check and publishing.
import React from 'react';
import {
    ReactFlow, Background, Controls, MiniMap, MarkerType, Handle, Position, ReactFlowProvider, useReactFlow,
    applyNodeChanges, type Node, type Edge, type NodeChange, type Connection, type NodeProps,
} from '@xyflow/react';
import type { Config, Graph, NodeType, PEdge, PNode, Problem, Reply, Texts, Who } from './types';
import { config, hoursText, outcomeLabel, outcomesOf, send, textOf, tr } from './util';
import { options } from './options';
import { Field, Hint, TextField } from './fields';
import { NodeProps as NodePanel } from './NodePanel';
import { Icon } from './icons';
import { kindOf, layout } from './graph';

const PALETTE: { group: string; types: { type: NodeType; kind?: 'task' | 'approval' }[] }[] = [
    { group: 'events', types: [{ type: 'start' }, { type: 'end' }] },
    { group: 'people', types: [{ type: 'task', kind: 'task' }, { type: 'task', kind: 'approval' }] },
    { group: 'system', types: [{ type: 'notify' }, { type: 'action' }, { type: 'subprocess' }] },
    { group: 'logic', types: [{ type: 'condition' }, { type: 'parallel' }, { type: 'join' }, { type: 'wait' }, { type: 'timer' }] },
];


/** "Who" in a few words for the step card. */
export function whoText(w: Who | undefined): string {
    const parts: string[] = [];
    const c = config();
    for (const s of c.catalog.selectors) {
        const v = w?.[s.key];
        if (!v) continue;
        if (s.type === 'flag') parts.push(s.short || s.label);
        else parts.push(s.options.find((o) => o.value === v)?.label ?? String(v));
    }
    if (w?.actor) parts.push(tr('who.actor_short'));
    if (w?.subject) parts.push(tr('who.subject_short'));
    if (w?.users?.length) parts.push(tr('who.people_count', { n: w.users.length }));
    return parts.join(', ');
}

function subtitle(n: PNode): string {
    const parts: string[] = [];
    if (n.type === 'task') {
        parts.push(whoText(n.assignee));
        if (n.due_hours) parts.push(hoursText(n.due_hours));
    } else if (n.type === 'timer') {
        parts.push(hoursText((n.days ?? 0) * 24 + (n.hours ?? 0)));
    } else if (n.type === 'wait') {
        parts.push(tr('summary.wait', { n: Object.keys(n.events ?? {}).length }));
        if (n.timeout_hours) parts.push(hoursText(n.timeout_hours));
    } else if (n.type === 'notify') {
        const channels = config().catalog.channels;
        parts.push((n.channels ?? [channels[0]?.key ?? 'inbox']).map((ch) => channels.find((c) => c.key === ch)?.label ?? ch).join(', '));
    } else if (n.type === 'condition') {
        parts.push(tr('summary.rules', { n: (n.rules ?? []).length }));
    } else if (n.type === 'action') {
        parts.push(config().catalog.actions?.find((a) => a.key === n.action)?.title ?? tr('action.choose'));
    } else if (n.type === 'subprocess') {
        parts.push(config().catalog.processes?.find((p) => p.key === n.process)?.label ?? tr('subprocess.choose'));
        if (n.wait === false) parts.push(tr('subprocess.no_wait_short'));
    } else if (n.type === 'end') {
        parts.push(outcomeLabel(n.result));
    }
    return parts.filter(Boolean).join(' · ');
}

type CardData = { node: PNode; problem: 'error' | 'warning' | null };

function Card({ data, selected }: NodeProps<Node<CardData>>) {
    const n = data.node;
    const k = kindOf(n);
    const round = n.type === 'start' || n.type === 'end';
    const diamond = ['condition', 'parallel', 'join'].includes(n.type);
    return (
        <div className={'fd-node fd-k-' + k + (round ? ' is-round' : '') + (diamond ? ' is-gate' : '') + (selected ? ' is-selected' : '') + (data.problem ? ' has-' + data.problem : '')}>
            {n.type !== 'start' && <Handle type="target" position={Position.Top} />}
            <span className="fd-node__tile"><Icon name={k} /></span>
            <span className="fd-node__text">
                <b>{textOf(n.name) || tr('types.' + k)}</b>
                <i>{subtitle(n) || tr('types.' + k)}</i>
            </span>
            {n.type !== 'end' && <Handle type="source" position={Position.Bottom} />}
        </div>
    );
}

const nodeTypes = { card: Card };

function toFlow(graph: Graph, problems: Problem[], warnings: Problem[]): Node<CardData>[] {
    return Object.entries(graph.nodes).map(([id, n], i) => ({
        id, type: 'card', position: { x: n.ui?.x ?? (i % 4) * 260, y: n.ui?.y ?? Math.floor(i / 4) * 140 },
        data: { node: n, problem: problems.some((p) => p.node === id) ? 'error' : (warnings.some((p) => p.node === id) ? 'warning' : null) },
    }));
}

function edgesOf(graph: Graph, selected: number | null): Edge[] {
    return graph.edges.map((e, i) => ({
        id: 'e' + i, source: e.from, target: e.to, label: e.on ? outcomeLabel(e.on) : (outcomesOf(graph.nodes[e.from]).length ? tr('edge.otherwise') : undefined),
        selected: selected === i, markerEnd: { type: MarkerType.ArrowClosed }, className: e.on ? 'fd-edge fd-edge--' + e.on : 'fd-edge',
    }));
}

function newId(graph: Graph, type: string): string {
    let i = 1;
    while (graph.nodes[type + '_' + i]) i++;
    return type + '_' + i;
}

function blankNode(type: NodeType, kind: 'task' | 'approval' | undefined, pos: { x: number; y: number }): PNode {
    const name: Texts = { [config().locale]: tr('types.' + (kind === 'approval' ? 'approval' : type)) };
    const base: PNode = { type, name, ui: { x: Math.round(pos.x), y: Math.round(pos.y) } };
    switch (type) {
        case 'task': return { ...base, kind: kind ?? 'task', title: { ...name }, assignee: config().defaults?.assignee ?? { actor: true }, priority: 2, due_hours: 24 };
        case 'wait': return { ...base, events: {}, timeout_hours: 72 };
        case 'timer': return { ...base, hours: 24, days: 0 };
        case 'condition': return { ...base, rules: [], else: 'else' };
        case 'notify': return { ...base, to: config().defaults?.notify_to ?? { actor: true }, title: { ...name }, body: {}, channels: [config().catalog.channels[0]?.key ?? 'inbox'] };
        case 'subprocess': return { ...base, process: '', wait: true };
        case 'action': return { ...base, action: '', params: {}, retries: 3, retry_minutes: 5, on_fail: 'task' };
        case 'end': return { ...base, result: 'done' };
        default: return base;
    }
}

type SaveState = 'saved' | 'saving' | 'dirty' | 'error' | 'conflict';

const METHOD = (name: 'save' | 'publish' | 'discard') => config().methods?.[name] ?? 'POST';

async function request(name: 'save' | 'publish' | 'discard', body?: unknown): Promise<Reply> {
    const o = options();
    const custom = o[name] as ((b?: any) => Promise<Reply>) | undefined;
    if (custom) return custom(body);
    const url = config().urls[name];
    if (!url) return { status: 0, json: null };
    return send(url, METHOD(name), body, config().headers ?? {});
}

function go(json: any) {
    const url = json?.redirect ?? config().urls.back;
    if (url) window.location.href = url;
}

function Inner({ cfg }: { cfg: Config }) {
    const [graph, setGraph] = React.useState<Graph>(() => ({ nodes: cfg.process.graph.nodes ?? {}, edges: cfg.process.graph.edges ?? [] }));
    const [name, setName] = React.useState<Texts>(cfg.process.name ?? {});
    const [about, setAbout] = React.useState<Texts>(cfg.process.description ?? {});
    const [trigger, setTrigger] = React.useState(cfg.process.trigger);
    const [selNode, setSelNode] = React.useState<string | null>(null);
    const [selEdge, setSelEdge] = React.useState<number | null>(null);
    const [problems, setProblems] = React.useState<{ errors: Problem[]; warnings: Problem[] }>({ errors: [], warnings: [] });
    const [state, setState] = React.useState<SaveState>('saved');
    const [message, setMessage] = React.useState<string | null>(null);
    const [savedAt, setSavedAt] = React.useState<string | null>(cfg.process.updated);
    const revision = React.useRef(cfg.revision);
    const dirty = React.useRef(false);
    const saving = React.useRef<Promise<boolean> | null>(null);
    const flow = useReactFlow();
    const [flowNodes, setFlowNodes] = React.useState<Node<CardData>[]>(() => toFlow(graph, [], []));

    React.useEffect(() => { setFlowNodes((prev) => {
        const sel = new Set(prev.filter((n) => n.selected).map((n) => n.id));
        return toFlow(graph, problems.errors, problems.warnings).map((n) => ({ ...n, selected: sel.has(n.id) }));
    }); }, [graph, problems]);

    const change = (next: Graph | ((g: Graph) => Graph)) => { setGraph(next); dirty.current = true; setState('dirty'); };

    const save = React.useCallback(async (force = false): Promise<boolean> => {
        if (saving.current) { await saving.current; }
        const run = (async () => {
            setState('saving');
            dirty.current = false;
            if (cfg.readOnly) { setState('saved'); return true; }
            const res = await request('save', { revision: revision.current, force, name, description: about, trigger, graph });
            if (res.status === 0) { setState('saved'); return true; }
            if (res.status === 409) { setState('conflict'); setMessage(res.json?.message ?? tr('state.conflict')); return false; }
            if (res.status !== 200) { setState('error'); setMessage(res.json?.message ?? tr('state.error')); dirty.current = true; return false; }
            revision.current = res.json.revision;
            setProblems({ errors: res.json.errors ?? [], warnings: res.json.warnings ?? [] });
            setSavedAt(new Date().toLocaleTimeString(cfg.locale, { hour: '2-digit', minute: '2-digit' }));
            setState(dirty.current ? 'dirty' : 'saved');
            setMessage(null);
            return true;
        })();
        saving.current = run;
        const ok = await run;
        saving.current = null;
        return ok;
    }, [graph, name, about, trigger]);

    // Autosave 1.2 s after a change
    React.useEffect(() => {
        if (state !== 'dirty') return;
        const timer = setTimeout(() => { void save(); }, 1200);
        return () => clearTimeout(timer);
    }, [graph, name, about, trigger, state]);

    // The first schema check right after opening
    React.useEffect(() => { void save(); }, []);

    React.useEffect(() => {
        const warn = (e: BeforeUnloadEvent) => { if (dirty.current || saving.current) { e.preventDefault(); e.returnValue = ''; } };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, []);

    const publish = async () => {
        if (!(await save())) return;
        const res = await request('publish');
        if (res.status === 200) {
            dirty.current = false;
            const o = options();
            if (o.onPublished) o.onPublished(res.json); else if (res.json?.redirect || cfg.urls.back) go(res.json); else setMessage(res.json?.message ?? null);
            return;
        }
        if (res.json?.errors) setProblems({ errors: res.json.errors, warnings: res.json.warnings ?? [] });
        setMessage(res.json?.message ?? tr('state.error'));
    };

    const discard = async () => {
        if (!window.confirm(tr('ui.discard_confirm'))) return;
        const res = await request('discard');
        if (res.status >= 200 && res.status < 300) {
            dirty.current = false;
            const o = options();
            if (o.onDiscarded) o.onDiscarded(res.json); else go(res.json);
            return;
        }
        setMessage(res.json?.message ?? tr('state.error'));
    };

    React.useEffect(() => { options().onChange?.(graph); }, [graph]);

    const addNode = (type: NodeType, kind?: 'task' | 'approval', at?: { x: number; y: number }) => {
        if (type === 'start' && Object.values(graph.nodes).some((n) => n.type === 'start')) { setMessage(tr('problems.many_starts')); return; }
        const pos = at ?? flow.screenToFlowPosition({ x: window.innerWidth / 2, y: window.innerHeight / 2 });
        const id = newId(graph, kind === 'approval' ? 'approval' : type);
        change((g) => ({ ...g, nodes: { ...g.nodes, [id]: blankNode(type, kind, pos) } }));
        setSelNode(id); setSelEdge(null);
    };

    const onNodesChange = (changes: NodeChange<Node<CardData>>[]) => {
        setFlowNodes((ns) => applyNodeChanges(changes, ns));
        const moved = changes.filter((c): c is Extract<NodeChange, { type: 'position' }> => c.type === 'position' && !!c.position && c.dragging === false);
        const removed = changes.filter((c) => c.type === 'remove').map((c) => (c as any).id as string);
        if (removed.length) {
            change((g) => {
                const nodes = { ...g.nodes };
                removed.forEach((id) => delete nodes[id]);
                return { nodes, edges: g.edges.filter((e) => !removed.includes(e.from) && !removed.includes(e.to)) };
            });
            setSelNode(null);
        }
        if (moved.length) {
            change((g) => {
                const nodes = { ...g.nodes };
                moved.forEach((m) => { if (nodes[m.id] && m.position) nodes[m.id] = { ...nodes[m.id], ui: { x: Math.round(m.position.x), y: Math.round(m.position.y) } }; });
                return { ...g, nodes };
            });
        }
    };

    const onConnect = (c: Connection) => {
        if (!c.source || !c.target || c.source === c.target) return;
        const from = graph.nodes[c.source];
        const used = graph.edges.filter((e) => e.from === c.source).map((e) => e.on ?? '');
        const free = outcomesOf(from).find((o) => !used.includes(o));
        const edge: PEdge = from?.type !== 'parallel' && free && used.includes('') ? { from: c.source, to: c.target, on: free } : { from: c.source, to: c.target };
        change((g) => ({ ...g, edges: [...g.edges, edge] }));
        setSelEdge(graph.edges.length); setSelNode(null);
    };

    const stats = {
        tasks: Object.values(graph.nodes).filter((n) => n.type === 'task').length,
        steps: Object.keys(graph.nodes).length,
    };
    const errors = problems.errors.length;

    const node = selNode ? graph.nodes[selNode] : null;
    const edge = selEdge !== null ? graph.edges[selEdge] : null;

    return (
        <div className="fd">
            <header className="fd-top">
                {cfg.urls.back && <a className="fd-btn fd-btn--ghost fd-btn--sm" href={cfg.urls.back} aria-label={tr('ui.back')}>←</a>}
                <input className="fd-input fd-top__name" value={textOf(name)} maxLength={120} aria-label={tr('process.name')} data-help={tr('help.process_name')} autoComplete="off" readOnly={cfg.readOnly}
                    onChange={(e) => { setName({ ...name, [cfg.locale]: e.target.value }); dirty.current = true; setState('dirty'); }} />
                <span className="fd-chip">{cfg.process.published_version ? tr('ui.draft_of', { v: cfg.process.published_version }) : tr('ui.draft_new')}</span>
                {cfg.readOnly ? <span className="fd-chip">{tr('ui.read_only')}</span> : <span className={'fd-state fd-state--' + state}>{tr('state.' + state, { time: savedAt ?? '' })}</span>}
                <span className={'fd-lamp ' + (errors ? 'is-bad' : 'is-ok')}>{errors ? tr('ui.errors', { n: errors }) : tr('ui.no_errors')}</span>
                <span className="fd-spacer" />
                {!cfg.readOnly && (cfg.urls.discard || options().discard) && <button className="fd-btn fd-btn--ghost fd-btn--sm" type="button" onClick={() => void discard()}>{tr('ui.discard')}</button>}
                {!cfg.readOnly && (cfg.urls.publish || options().publish) && <button className="fd-btn fd-btn--primary fd-btn--sm" type="button" disabled={errors > 0 || state === 'saving'} onClick={() => void publish()}>{tr('ui.publish')}</button>}
            </header>
            {message && <div className="fd-message" role="alert">{message}
                {state === 'conflict' && <button type="button" className="fd-btn fd-btn--sm" onClick={() => void save(true)}>{tr('ui.overwrite')}</button>}
                <button type="button" className="fd-btn fd-btn--sm fd-btn--ghost" onClick={() => setMessage(null)}>×</button></div>}
            <div className="fd-work">
                <aside className="fd-palette" aria-label={tr('palette.title')}>
                    {PALETTE.map((g) => (
                        <div className="fd-pg" key={g.group}>
                            <div className="fd-pg__t">{tr('palette.' + g.group)}</div>
                            {g.types.map((it) => {
                                const k = it.kind === 'approval' ? 'approval' : it.type;
                                return (
                                    <button key={k} type="button" className={'fd-pi fd-k-' + k} draggable={!cfg.readOnly} disabled={cfg.readOnly}
                                        onDragStart={(e) => { e.dataTransfer.setData('application/x-flow-node', JSON.stringify(it)); e.dataTransfer.effectAllowed = 'move'; }}
                                        onClick={() => addNode(it.type, it.kind)}>
                                        <span className="fd-node__tile"><Icon name={k} /></span>
                                        <span className="fd-pi__t"><b>{tr('types.' + k)}</b><i>{tr('palette.about.' + k)}</i></span>
                                    </button>
                                );
                            })}
                        </div>
                    ))}
                    <p className="fd-note">{tr('palette.note')}</p>
                </aside>
                <section className="fd-stage" aria-label={tr('ui.canvas')}
                    onDragOver={(e) => { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; }}
                    onDrop={(e) => {
                        const raw = e.dataTransfer.getData('application/x-flow-node');
                        if (!raw) return;
                        e.preventDefault();
                        const it = JSON.parse(raw);
                        addNode(it.type, it.kind, flow.screenToFlowPosition({ x: e.clientX, y: e.clientY }));
                    }}>
                    <div className="fd-stage__bar">
                        <button type="button" className="fd-btn fd-btn--sm fd-btn--ghost" onClick={() => flow.fitView({ padding: 0.2 })}>{tr('ui.fit')}</button>
                        <button type="button" className="fd-btn fd-btn--sm fd-btn--ghost" onClick={() => { change((g) => layout(g)); setTimeout(() => flow.fitView({ padding: 0.2 }), 50); }}>{tr('ui.layout')}</button>
                        <span className="fd-spacer" />
                        <span className="fd-chip">{tr('ui.stats', { steps: stats.steps, tasks: stats.tasks })}</span>
                    </div>
                    <ReactFlow<Node<CardData>, Edge>
                        nodes={flowNodes}
                        edges={edgesOf(graph, selEdge)}
                        nodeTypes={nodeTypes}
                        onNodesChange={onNodesChange}
                        onConnect={onConnect}
                        nodesDraggable={!cfg.readOnly} nodesConnectable={!cfg.readOnly} edgesReconnectable={false}
                        onNodeClick={(_, n) => { setSelNode(n.id); setSelEdge(null); }}
                        onEdgeClick={(_, e) => { setSelEdge(Number(e.id.slice(1))); setSelNode(null); }}
                        onPaneClick={() => { setSelNode(null); setSelEdge(null); }}
                        onEdgesDelete={(list) => change((g) => ({ ...g, edges: g.edges.filter((_, i) => !list.some((x) => x.id === 'e' + i)) }))}
                        deleteKeyCode={cfg.readOnly ? null : ['Delete']}
                        fitView fitViewOptions={{ padding: 0.2 }} minZoom={0.2} maxZoom={1.6}
                        proOptions={{ hideAttribution: true }}
                    >
                        <Background gap={20} size={1} />
                        <Controls showInteractive={false} />
                        <MiniMap pannable zoomable nodeStrokeWidth={3} />
                    </ReactFlow>
                </section>
                <aside className="fd-props" aria-label={tr('ui.properties')} inert={cfg.readOnly ? true : undefined}>
                    {node && selNode ? (
                        <NodePanel id={selNode} node={node}
                            onChange={(n) => change((g) => ({ ...g, nodes: { ...g.nodes, [selNode]: n } }))}
                            onDelete={() => { change((g) => { const nodes = { ...g.nodes }; delete nodes[selNode]; return { nodes, edges: g.edges.filter((e) => e.from !== selNode && e.to !== selNode) }; }); setSelNode(null); }}
                            onDuplicate={() => { const id = newId(graph, node.type); change((g) => ({ ...g, nodes: { ...g.nodes, [id]: { ...JSON.parse(JSON.stringify(node)), ui: { x: (node.ui?.x ?? 0) + 40, y: (node.ui?.y ?? 0) + 40 } } } })); setSelNode(id); }} />
                    ) : edge && selEdge !== null ? (
                        <EdgePanel edge={edge} graph={graph}
                            onChange={(e) => change((g) => ({ ...g, edges: g.edges.map((x, i) => (i === selEdge ? e : x)) }))}
                            onDelete={() => { change((g) => ({ ...g, edges: g.edges.filter((_, i) => i !== selEdge) })); setSelEdge(null); }} />
                    ) : (
                        <ProcessPanel name={name} about={about} trigger={trigger}
                            onName={(v) => { setName(v); dirty.current = true; setState('dirty'); }}
                            onAbout={(v) => { setAbout(v); dirty.current = true; setState('dirty'); }}
                            onTrigger={(v) => { setTrigger(v); dirty.current = true; setState('dirty'); }} />
                    )}
                    <Problems list={problems} graph={graph} onPick={(id) => { if (id) { setSelNode(id); setSelEdge(null); const n = graph.nodes[id]; if (n?.ui) flow.setCenter(n.ui.x + 100, n.ui.y + 30, { zoom: 1, duration: 300 }); } }} />
                </aside>
            </div>
        </div>
    );
}

function EdgePanel({ edge, graph, onChange, onDelete }: { edge: PEdge; graph: Graph; onChange: (e: PEdge) => void; onDelete: () => void }) {
    const from = graph.nodes[edge.from];
    const options = outcomesOf(from);
    return (
        <div className="fd-panel">
            <h2 className="fd-panel__t">{tr('edge.title')}</h2>
            <p className="fd-muted">{textOf(from?.name) || edge.from} → {textOf(graph.nodes[edge.to]?.name) || edge.to}</p>
            {from?.type === 'parallel' ? <p className="fd-help-text">{tr('edge.parallel')}</p> : (
                <Field label={tr('edge.when')} help="edge_when" id="fd-edge-on">
                    <select id="fd-edge-on" className="fd-input" value={edge.on ?? ''} data-help-skip onChange={(e) => onChange(e.target.value ? { ...edge, on: e.target.value } : { from: edge.from, to: edge.to })}>
                        <option value="">{tr('edge.otherwise')}</option>
                        {options.map((o) => <option key={o} value={o}>{outcomeLabel(o)}</option>)}
                        {edge.on && !options.includes(edge.on) && <option value={edge.on}>{outcomeLabel(edge.on)}</option>}
                    </select>
                </Field>
            )}
            <button type="button" className="fd-btn fd-btn--sm" onClick={onDelete}>{tr('edge.delete')}</button>
        </div>
    );
}

function ProcessPanel({ name, about, trigger, onName, onAbout, onTrigger }: {
    name: Texts; about: Texts; trigger: { event: string; once_per_subject: boolean };
    onName: (v: Texts) => void; onAbout: (v: Texts) => void; onTrigger: (v: { event: string; once_per_subject: boolean }) => void;
}) {
    const c = config();
    return (
        <div className="fd-panel">
            <h2 className="fd-panel__t">{tr('process.title')}</h2>
            <TextField label={tr('process.name')} help="process_name" value={name} onChange={onName} max={120} />
            <TextField label={tr('process.description')} help="process_description" value={about} onChange={onAbout} multiline max={1000} />
            <Field label={tr('process.trigger')} help="process_trigger" id="fd-trigger">
                <select id="fd-trigger" className="fd-input" value={trigger.event} data-help-skip onChange={(e) => onTrigger({ ...trigger, event: e.target.value })}>
                    <option value="manual">{tr('process.manual')}</option>
                    {c.catalog.events.map((ev) => <option key={ev.key} value={ev.key}>{ev.label}</option>)}
                </select>
            </Field>
            {trigger.event !== 'manual' && (
                <label className="fd-check"><input type="checkbox" checked={trigger.once_per_subject} data-help={tr('help.process_once')}
                    onChange={(e) => onTrigger({ ...trigger, once_per_subject: e.target.checked })} /> {tr('process.once')}</label>
            )}
            <p className="fd-help-text">{tr('process.select_hint')}</p>
        </div>
    );
}

function Problems({ list, graph, onPick }: { list: { errors: Problem[]; warnings: Problem[] }; graph: Graph; onPick: (id: string | null) => void }) {
    if (!list.errors.length && !list.warnings.length) return null;
    const row = (p: Problem, kind: string, i: number) => (
        <li key={kind + i} className={'fd-problem fd-problem--' + kind}>
            <button type="button" onClick={() => onPick(p.node)}>
                <b>{p.node ? (textOf(graph.nodes[p.node]?.name) || p.node) + ': ' : ''}</b>{tr('problems.' + p.code)}
            </button>
        </li>
    );
    return (
        <section className="fd-problems" aria-label={tr('ui.problems')}>
            <h3>{tr('ui.problems')} <Hint k="problems" /></h3>
            <ul>{list.errors.map((p, i) => row(p, 'error', i))}{list.warnings.map((p, i) => row(p, 'warning', i))}</ul>
        </section>
    );
}

export default function Designer({ cfg }: { cfg: Config }) {
    return <ReactFlowProvider><Inner cfg={cfg} /></ReactFlowProvider>;
}
