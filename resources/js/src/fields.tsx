// Fields of the properties panel: "?" help, a text in the person's language, "who", "event → result" pairs.
import React from 'react';
import type { Person, Texts, Who } from './types';
import { config, send, setText, textOf, tr, OUTCOME_RE } from './util';
import { options } from './options';

declare global { interface Window { OperatorFieldHelp?: { ready?: boolean } } }

/**
 * "?" next to a field. If the page has its own help script (window.OperatorFieldHelp), the button is served by it
 * (class fh-btn, attribute data-fh-text); otherwise the designer shows its own popover.
 */
export function Hint({ k, text: raw }: { k?: string; text?: string }) {
    const text = raw ?? tr('help.' + (k ?? ''));
    const [open, setOpen] = React.useState(false);
    const global = !!window.OperatorFieldHelp?.ready;
    if (!text || text === 'help.' + (k ?? '')) return null;
    return (
        <span className="fd-hint">
            <button type="button" className="fd-hint__btn fh-btn" data-fh-text={text} aria-label={text} aria-expanded={global ? undefined : open}
                onClick={(e) => { e.preventDefault(); if (!global) setOpen(!open); }} onBlur={() => setOpen(false)}>?</button>
            {!global && open && <span className="fd-hint__pop" role="tooltip">{text}</span>}
        </span>
    );
}

export function Field({ label, help, helpText, children, id }: { label: string; help?: string; helpText?: string; children: React.ReactNode; id?: string }) {
    return (
        <div className="fd-field">
            <label htmlFor={id}>{label} <Hint k={help} text={helpText} /></label>
            {children}
        </div>
    );
}

let seq = 0;
export function useId(prefix: string) { const ref = React.useRef(''); if (!ref.current) { ref.current = prefix + '-' + (++seq); } return ref.current; }

export function TextField({ label, help, value, onChange, multiline, max }: {
    label: string; help: string; value: Texts | string | undefined; onChange: (v: Texts) => void; multiline?: boolean; max?: number;
}) {
    const id = useId('fd-t');
    const current = textOf(value);
    const others = typeof value === 'object' && value ? Object.keys(value).filter((l) => l !== config().locale) : [];
    return (
        <Field label={label} help={help} id={id}>
            {multiline
                ? <textarea id={id} className="fd-input" rows={3} maxLength={max ?? 4000} value={current} autoComplete="off" data-help-skip onChange={(e) => onChange(setText(value, e.target.value))} />
                : <input id={id} className="fd-input" maxLength={max ?? 255} value={current} autoComplete="off" data-help-skip onChange={(e) => onChange(setText(value, e.target.value))} />}
            {others.length > 0 && <span className="fd-help-text">{tr('ui.other_languages', { list: others.join(', ') })}</span>}
        </Field>
    );
}

export function NumberField({ label, help, value, onChange, min = 0, max = 8760, step = 1 }: {
    label: string; help: string; value: number | undefined; onChange: (v: number) => void; min?: number; max?: number; step?: number;
}) {
    const id = useId('fd-n');
    return (
        <Field label={label} help={help} id={id}>
            <input id={id} className="fd-input" type="number" min={min} max={max} step={step} value={value ?? 0} autoComplete="off" data-help-skip
                onChange={(e) => onChange(Math.max(min, Math.min(max, Number(e.target.value) || 0)))} />
        </Field>
    );
}

async function findPeople(query: string, ids: string[]): Promise<Person[]> {
    const o = options();
    if (o.searchPeople) return o.searchPeople(query, ids);
    const c = config();
    if (!c.urls.people) return [];
    const url = c.urls.people + (c.urls.people.includes('?') ? '&' : '?') + (ids.length ? 'ids=' + ids.map(encodeURIComponent).join(',') : 'q=' + encodeURIComponent(query));
    const res = await send(url, 'GET', undefined, c.headers ?? {});
    return res.status === 200 ? ((res.json?.people ?? []) as any[]).map((p) => ({ id: String(p.id), name: String(p.name ?? p.id) })) : [];
}

/** The "who" of a step: the selectors of your application, the person the process is about, whoever decided last, specific people. */
export function WhoField({ label, help, value, onChange, allowEmpty }: { label: string; help: string; value: Who | undefined; onChange: (w: Who) => void; allowEmpty?: boolean }) {
    const w = value ?? {};
    const c = config();
    const set = (patch: Partial<Who>) => {
        const next: Who = { ...w, ...patch };
        Object.keys(next).forEach((k) => { const v = next[k]; if (v === undefined || v === '' || v === false || (Array.isArray(v) && v.length === 0)) delete next[k]; });
        onChange(next);
    };
    const base = useId('fd-w');
    const [query, setQuery] = React.useState('');
    const [found, setFound] = React.useState<Person[]>([]);
    const [names, setNames] = React.useState<Record<string, string>>({});
    const users = (w.users ?? []).map(String);
    const canSearch = !!(c.urls.people || options().searchPeople);
    React.useEffect(() => {
        const ids = users.filter((id) => !names[id]);
        if (ids.length === 0 || !canSearch) return;
        findPeople('', ids).then((list) => setNames((n) => ({ ...n, ...Object.fromEntries(list.map((p) => [p.id, p.name])) }))).catch(() => undefined);
    }, [w.users]);
    React.useEffect(() => {
        if (query.trim().length < 2) { setFound([]); return; }
        const timer = setTimeout(() => { findPeople(query.trim(), []).then(setFound).catch(() => setFound([])); }, 300);
        return () => clearTimeout(timer);
    }, [query]);
    const empty = Object.keys(w).length === 0;
    const selects = c.catalog.selectors.filter((s) => s.type === 'select');
    const flags = c.catalog.selectors.filter((s) => s.type === 'flag');
    return (
        <fieldset className="fd-who" data-help={tr('help.' + help)}>
            <legend>{label} <Hint k={help} /></legend>
            {empty && !allowEmpty && <p className="fd-warn">{tr('who.none')}</p>}
            {selects.map((s, i) => {
                const id = base + '-' + i;
                const current = typeof w[s.key] === 'string' ? (w[s.key] as string) : '';
                return (
                    <div className="fd-row" key={s.key}>
                        <label htmlFor={id} className="fd-sub">{s.label}</label>
                        <select id={id} className="fd-input" value={current} data-help-skip onChange={(e) => set({ [s.key]: e.target.value || undefined })}>
                            <option value="">—</option>
                            {s.options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                            {current && !s.options.some((o) => o.value === current) && <option value={current}>{current}</option>}
                        </select>
                    </div>
                );
            })}
            <div className="fd-checks">
                <label><input type="checkbox" data-help-skip checked={!!w.actor} onChange={(e) => set({ actor: e.target.checked })} /> {tr('who.actor')}</label>
                <label><input type="checkbox" data-help-skip checked={!!w.subject} onChange={(e) => set({ subject: e.target.checked })} /> {tr('who.subject')}</label>
                {flags.map((s) => (
                    <label key={s.key}><input type="checkbox" data-help-skip checked={!!w[s.key]} onChange={(e) => set({ [s.key]: e.target.checked })} /> {s.label}</label>
                ))}
            </div>
            {(canSearch || users.length > 0) && <div className="fd-people">
                {users.map((id) => (
                    <span key={id} className="fd-chip">{names[id] ?? id}
                        <button type="button" aria-label={tr('ui.remove')} onClick={() => set({ users: users.filter((u) => u !== id) })}>×</button></span>
                ))}
                {canSearch && <input className="fd-input" placeholder={tr('who.people_search')} value={query} aria-label={tr('who.people_search')} autoComplete="off"
                    data-help={tr('help.who_users')} onChange={(e) => setQuery(e.target.value)} />}
                {found.length > 0 && <ul className="fd-found">{found.filter((p) => !users.includes(p.id)).map((p) => (
                    <li key={p.id}><button type="button" onClick={() => { setNames((n) => ({ ...n, [p.id]: p.name })); set({ users: [...users, p.id].slice(0, 20) }); setQuery(''); }}>{p.name}</button></li>
                ))}</ul>}
            </div>}
        </fieldset>
    );
}

/** Event → result (wait.events, task.close_on). */
export function EventMapField({ label, help, value, onChange }: { label: string; help: string; value: Record<string, string> | undefined; onChange: (v: Record<string, string>) => void }) {
    const rows = Object.entries(value ?? {});
    const events = config().catalog.events;
    const put = (list: [string, string][]) => onChange(Object.fromEntries(list.filter(([e]) => e)));
    return (
        <fieldset className="fd-map" data-help={tr('help.' + help)}>
            <legend>{label} <Hint k={help} /></legend>
            {rows.map(([event, outcome], i) => (
                <div className="fd-map__row" key={i}>
                    <select className="fd-input" value={event} aria-label={tr('map.event')} data-help-skip onChange={(e) => { const next = [...rows]; next[i] = [e.target.value, outcome]; put(next); }}>
                        {events.map((ev) => <option key={ev.key} value={ev.key}>{ev.label}</option>)}
                        {!events.some((ev) => ev.key === event) && <option value={event}>{event}</option>}
                    </select>
                    <input className={'fd-input' + (OUTCOME_RE.test(outcome) ? '' : ' is-invalid')} value={outcome} aria-label={tr('map.outcome')} autoComplete="off" data-help-skip
                        onChange={(e) => { const next = [...rows]; next[i] = [event, e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '')]; put(next); }} />
                    <button type="button" className="fd-btn fd-btn--sm fd-btn--ghost" aria-label={tr('ui.remove')} onClick={() => put(rows.filter((_, j) => j !== i))}>×</button>
                </div>
            ))}
            {events.length > 0 && <button type="button" className="fd-btn fd-btn--sm" onClick={() => {
                const free = events.find((ev) => !(ev.key in (value ?? {})));
                if (free) put([...rows, [free.key, free.key.replace(/[^a-z0-9_]/g, '_').replace(/^[^a-z]+/, '').slice(0, 32) || 'done']]);
            }}>+ {tr('map.add')}</button>}
        </fieldset>
    );
}
