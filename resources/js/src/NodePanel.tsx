// Properties of a step: fields by the kind of step (task, approval, wait, timer, condition, notification, action, subprocess, end).
import React from 'react';
import type { PNode, Rule, Texts } from './types';
import { config, outcomeLabel, setText, textOf, tr, OUTCOME_RE } from './util';
import { EventMapField, Field, Hint, NumberField, TextField, WhoField } from './fields';
import { Icon } from './icons';


export function NodeProps({ id, node, onChange, onDelete, onDuplicate }: {
    id: string; node: PNode; onChange: (n: PNode) => void; onDelete: () => void; onDuplicate: () => void;
}) {
    const set = (patch: Partial<PNode>) => onChange({ ...node, ...patch });
    const k = node.type === 'task' && node.kind === 'approval' ? 'approval' : node.type;
    return (
        <div className="fd-panel">
            <div className="fd-panel__head">
                <span className={'fd-node__tile fd-k-' + k}><Icon name={k} /></span>
                <div className="fd-grow"><h2 className="fd-panel__t">{textOf(node.name) || tr('types.' + k)}</h2><span className="fd-muted">{tr('types.' + k)} · {id}</span></div>
                {node.type !== 'start' && <button type="button" className="fd-btn fd-btn--sm fd-btn--ghost" onClick={onDuplicate} aria-label={tr('ui.duplicate')} title={tr('ui.duplicate')}>⧉</button>}
            </div>
            <TextField label={tr('node.name')} help="node_name" value={node.name} onChange={(v) => set({ name: v })} max={120} />

            {node.type === 'task' && <TaskFields node={node} set={set} />}
            {node.type === 'wait' && <>
                <EventMapField label={tr('wait.events')} help="wait_events" value={node.events} onChange={(v) => set({ events: v })} />
                <NumberField label={tr('wait.timeout')} help="wait_timeout" value={node.timeout_hours} onChange={(v) => set({ timeout_hours: v })} />
            </>}
            {node.type === 'timer' && <div className="fd-two">
                <NumberField label={tr('timer.days')} help="timer_days" value={node.days} max={365} onChange={(v) => set({ days: v })} />
                <NumberField label={tr('timer.hours')} help="timer_hours" value={node.hours} onChange={(v) => set({ hours: v })} step={0.5} />
            </div>}
            {node.type === 'condition' && <ConditionFields node={node} set={set} />}
            {node.type === 'notify' && <>
                <WhoField label={tr('notify.to')} help="notify_to" value={node.to} onChange={(v) => set({ to: v })} />
                <TextField label={tr('notify.title')} help="notify_title" value={node.title} onChange={(v) => set({ title: v })} max={200} />
                <TextField label={tr('notify.body')} help="notify_body" value={node.body} onChange={(v) => set({ body: v })} multiline max={2000} />
                <Field label={tr('notify.url')} help="notify_url" id="fd-nurl">
                    <input autoComplete="off" id="fd-nurl" className="fd-input" value={node.url ?? ''} maxLength={500} placeholder="https://…" data-help-skip onChange={(e) => set({ url: e.target.value })} />
                </Field>
                <fieldset className="fd-checks" data-help={tr('help.notify_channels')}>
                    <legend>{tr('notify.channels')} <Hint k="notify_channels" /></legend>
                    {config().catalog.channels.map((ch) => {
                        const fallback = [config().catalog.channels[0]?.key ?? 'inbox'];
                        return <label key={ch.key}><input type="checkbox" data-help-skip checked={(node.channels ?? fallback).includes(ch.key)} onChange={(e) => {
                            const list = new Set(node.channels ?? fallback);
                            if (e.target.checked) list.add(ch.key); else list.delete(ch.key);
                            set({ channels: Array.from(list) });
                        }} /> {ch.label}</label>;
                    })}
                </fieldset>
            </>}
            {node.type === 'action' && <ActionFields node={node} set={set} />}
            {node.type === 'subprocess' && <>
                <Field label={tr('subprocess.process')} help="subprocess_process" id="fd-sub">
                    <select id="fd-sub" className={'fd-input' + (node.process ? '' : ' is-invalid')} value={node.process ?? ''} data-help-skip onChange={(e) => set({ process: e.target.value })}>
                        <option value="">{tr('subprocess.choose')}</option>
                        {(config().catalog.processes ?? []).map((p) => <option key={p.key} value={p.key}>{p.label}</option>)}
                    </select>
                </Field>
                <label className="fd-check"><input type="checkbox" checked={node.wait !== false} data-help={tr('help.subprocess_wait')}
                    onChange={(e) => set({ wait: e.target.checked })} /> {tr('subprocess.wait')}</label>
                <p className="fd-help-text">{tr('about.subprocess')}</p>
            </>}
            {node.type === 'end' && <OutcomeInput label={tr('end.result')} help="end_result" value={node.result ?? 'done'} onChange={(v) => set({ result: v })} />}
            {(node.type === 'parallel' || node.type === 'join' || node.type === 'start') && <p className="fd-help-text">{tr('about.' + node.type)}</p>}

            {node.type !== 'start' && <button type="button" className="fd-btn fd-btn--sm fd-danger" onClick={() => { if (window.confirm(tr('ui.delete_confirm'))) onDelete(); }}>{tr('ui.delete_step')}</button>}
        </div>
    );
}

function TaskFields({ node, set }: { node: PNode; set: (p: Partial<PNode>) => void }) {
    const checklist = (node.checklist ?? []).map((i) => textOf(i as Texts | string)).join('\n');
    const [showFallback, setShowFallback] = React.useState(!!node.fallback && Object.keys(node.fallback).length > 0);
    return <>
        <Field label={tr('task.kind')} help="task_kind" id="fd-kind">
            <select id="fd-kind" className="fd-input" value={node.kind ?? 'task'} data-help-skip onChange={(e) => set({ kind: e.target.value as 'task' | 'approval' })}>
                <option value="task">{tr('types.task')}</option>
                <option value="approval">{tr('types.approval')}</option>
            </select>
        </Field>
        <TextField label={tr('task.title')} help="task_title" value={node.title} onChange={(v) => set({ title: v })} />
        <TextField label={tr('task.description')} help="task_description" value={node.description} onChange={(v) => set({ description: v })} multiline />
        <WhoField label={tr('task.assignee')} help="task_assignee" value={node.assignee} onChange={(v) => set({ assignee: v })} />
        <label className="fd-check"><input type="checkbox" checked={showFallback} data-help={tr('help.task_fallback')} onChange={(e) => { setShowFallback(e.target.checked); if (!e.target.checked) set({ fallback: undefined }); }} /> {tr('task.fallback_on')}</label>
        {showFallback && <WhoField label={tr('task.fallback')} help="task_fallback" value={node.fallback} allowEmpty onChange={(v) => set({ fallback: v })} />}
        <div className="fd-two">
            <Field label={tr('task.priority')} help="task_priority" id="fd-prio">
                <select id="fd-prio" className="fd-input" value={node.priority ?? 2} data-help-skip onChange={(e) => set({ priority: Number(e.target.value) })}>
                    {[1, 2, 3, 4].map((p) => <option key={p} value={p}>{tr('priority.' + p)}</option>)}
                </select>
            </Field>
            <NumberField label={tr('task.due')} help="task_due" value={node.due_hours} onChange={(v) => set({ due_hours: v })} />
        </div>
        <Field label={tr('task.checklist')} help="task_checklist" id="fd-check">
            <textarea autoComplete="off" id="fd-check" className="fd-input" rows={3} value={checklist} data-help-skip
                onChange={(e) => set({ checklist: e.target.value.split('\n').slice(0, 30).map((line, i) => setText((node.checklist ?? [])[i] as Texts | string, line)) })} />
        </Field>
        <Field label={tr('task.url')} help="task_url" id="fd-url">
            <input autoComplete="off" id="fd-url" className="fd-input" value={node.url ?? ''} maxLength={500} placeholder="https://…" data-help-skip onChange={(e) => set({ url: e.target.value })} />
        </Field>
        <fieldset className="fd-group" data-help={tr('help.task_escalate')}>
            <legend>{tr('task.escalate')} <Hint k="task_escalate" /></legend>
            <NumberField label={tr('task.escalate_after')} help="task_escalate_after" value={node.escalate?.after_hours} onChange={(v) => set({ escalate: { after_hours: v, to: node.escalate?.to ?? config().defaults?.escalate_to ?? {} } })} />
            {(node.escalate?.after_hours ?? 0) > 0 && <WhoField label={tr('task.escalate_to')} help="task_escalate_to" value={node.escalate?.to} onChange={(v) => set({ escalate: { after_hours: node.escalate?.after_hours ?? 0, to: v } })} />}
        </fieldset>
        <EventMapField label={tr('task.close_on')} help="task_close_on" value={node.close_on} onChange={(v) => set({ close_on: v })} />
    </>;
}

/** System action: the action, its fields (described by the action), retries and what to do if it fails. */
function ActionFields({ node, set }: { node: PNode; set: (p: Partial<PNode>) => void }) {
    const actions = config().catalog.actions ?? [];
    const def = actions.find((a) => a.key === node.action);
    const params = node.params ?? {};
    const put = (name: string, value: string | number | boolean | null) => set({ params: { ...params, [name]: value } });
    const choose = (key: string) => {
        const next = actions.find((a) => a.key === key);
        const defaults: Record<string, string | number | boolean | null> = {};
        (next?.params ?? []).forEach((p) => { if (p.default !== undefined) defaults[p.name] = p.default; });
        set({ action: key, params: defaults });
    };
    return <>
        <Field label={tr('action.action')} help="action_action" id="fd-act">
            <select id="fd-act" className={'fd-input' + (node.action ? '' : ' is-invalid')} value={node.action ?? ''} data-help-skip onChange={(e) => choose(e.target.value)}>
                <option value="">{tr('action.choose')}</option>
                {actions.map((a) => <option key={a.key} value={a.key}>{a.title}</option>)}
            </select>
        </Field>
        {actions.length === 0 && <p className="fd-help-text">{tr('action.no_actions')}</p>}
        {def && <p className="fd-help-text">{def.description}</p>}
        {def?.params.map((p) => {
            const id = 'fd-ap-' + p.name;
            const value = params[p.name] ?? p.default ?? '';
            const invalid = p.required && (value === '' || value === null);
            if (p.type === 'bool') {
                return <label key={p.name} className="fd-check"><input type="checkbox" checked={!!value} data-help={p.help} onChange={(e) => put(p.name, e.target.checked)} /> {p.label}</label>;
            }
            return (
                <Field key={p.name} label={p.label + (p.required ? ' *' : '')} helpText={p.help} id={id}>
                    {p.type === 'select'
                        ? <select id={id} className={'fd-input' + (invalid ? ' is-invalid' : '')} value={String(value)} data-help-skip onChange={(e) => put(p.name, e.target.value)}>
                            <option value="">{tr('action.choose_value')}</option>
                            {(p.options ?? []).map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                        </select>
                        : p.type === 'textarea'
                            ? <textarea autoComplete="off" id={id} className={'fd-input' + (invalid ? ' is-invalid' : '')} rows={3} maxLength={2000} value={String(value)} placeholder={p.placeholder} data-help-skip onChange={(e) => put(p.name, e.target.value)} />
                            : <input autoComplete="off" id={id} className={'fd-input' + (invalid ? ' is-invalid' : '')} type={p.type === 'number' ? 'number' : 'text'} maxLength={2000} value={String(value)}
                                placeholder={p.placeholder} data-help-skip onChange={(e) => put(p.name, p.type === 'number' ? Number(e.target.value) || 0 : e.target.value)} />}
                    {p.type === 'select' && (p.options ?? []).length === 0 && <span className="fd-help-text">{tr('action.no_options')}</span>}
                </Field>
            );
        })}
        <div className="fd-two">
            <NumberField label={tr('action.retries')} help="action_retries" value={node.retries ?? 3} max={10} onChange={(v) => set({ retries: v })} />
            <NumberField label={tr('action.retry_minutes')} help="action_retry_minutes" value={node.retry_minutes ?? 5} min={1} max={1440} onChange={(v) => set({ retry_minutes: v })} />
        </div>
        <Field label={tr('action.on_fail')} help="action_on_fail" id="fd-onfail">
            <select id="fd-onfail" className="fd-input" value={node.on_fail ?? 'task'} data-help-skip onChange={(e) => set({ on_fail: e.target.value as 'task' | 'line' })}>
                <option value="task">{tr('action.on_fail_task')}</option>
                <option value="line">{tr('action.on_fail_line')}</option>
            </select>
        </Field>
        {(node.on_fail ?? 'task') === 'task' && <WhoField label={tr('action.fallback')} help="action_fallback" value={node.fallback} allowEmpty onChange={(v) => set({ fallback: v })} />}
    </>;
}

function OutcomeInput({ label, help, value, onChange }: { label: string; help: string; value: string; onChange: (v: string) => void }) {
    const known = Object.keys(config().catalog.outcomes);
    const id = 'fd-o-' + help;
    return (
        <Field label={label} help={help} id={id}>
            <input autoComplete="off" id={id} className={'fd-input' + (OUTCOME_RE.test(value) ? '' : ' is-invalid')} list={id + '-list'} value={value} data-help-skip
                onChange={(e) => onChange(e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, ''))} />
            <datalist id={id + '-list'}>{known.map((o) => <option key={o} value={o}>{outcomeLabel(o)}</option>)}</datalist>
            <span className="fd-help-text">{outcomeLabel(value)}</span>
        </Field>
    );
}

function ConditionFields({ node, set }: { node: PNode; set: (p: Partial<PNode>) => void }) {
    const rules = node.rules ?? [];
    const ops = config().catalog.operators;
    const put = (list: Rule[]) => set({ rules: list });
    return <>
        <fieldset className="fd-group" data-help={tr('help.condition_rules')}>
            <legend>{tr('condition.rules')} <Hint k="condition_rules" /></legend>
            {rules.map((r, i) => (
                <div className="fd-rule" key={i}>
                    <input autoComplete="off" className="fd-input" list="fd-paths" value={r.if[0]} aria-label={tr('condition.path')} data-help-skip
                        onChange={(e) => { const next = [...rules]; next[i] = { ...r, if: [e.target.value, r.if[1], r.if[2]] }; put(next); }} />
                    <select className="fd-input" value={r.if[1]} aria-label={tr('condition.operator')} data-help-skip
                        onChange={(e) => { const next = [...rules]; next[i] = { ...r, if: [r.if[0], e.target.value, r.if[2]] }; put(next); }}>
                        {Object.entries(ops).map(([op, label]) => <option key={op} value={op}>{label}</option>)}
                    </select>
                    {!['empty', 'not_empty'].includes(r.if[1]) && <input autoComplete="off" className="fd-input" value={Array.isArray(r.if[2]) ? r.if[2].join(', ') : (r.if[2] ?? '')} aria-label={tr('condition.value')} data-help-skip
                        onChange={(e) => { const next = [...rules]; next[i] = { ...r, if: [r.if[0], r.if[1], e.target.value] }; put(next); }} />}
                    <span className="fd-rule__then">→</span>
                    <input autoComplete="off" className={'fd-input' + (OUTCOME_RE.test(r.then) ? '' : ' is-invalid')} value={r.then} aria-label={tr('condition.then')} data-help-skip
                        onChange={(e) => { const next = [...rules]; next[i] = { ...r, then: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '') }; put(next); }} />
                    <button type="button" className="fd-btn fd-btn--sm fd-btn--ghost" aria-label={tr('ui.remove')} onClick={() => put(rules.filter((_, j) => j !== i))}>×</button>
                </div>
            ))}
            <datalist id="fd-paths">{(config().catalog.paths ?? []).map((p) => <option key={p} value={p} />)}</datalist>
            <button type="button" className="fd-btn fd-btn--sm" onClick={() => put([...rules, { if: ['data.label', '=', ''], then: 'yes' }])}>+ {tr('condition.add')}</button>
        </fieldset>
        <OutcomeInput label={tr('condition.else')} help="condition_else" value={node.else ?? 'else'} onChange={(v) => set({ else: v })} />
    </>;
}
