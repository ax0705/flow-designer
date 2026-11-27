// Helpers: texts by locale, interface strings, step outcomes, requests.
import type { Config, PNode, Reply, Texts } from './types';

let cfg: Config;
export function setConfig(c: Config) { cfg = c; }
export function config(): Config { return cfg; }

/** Interface string from config.t by a dotted path, with :name placeholders. */
export function tr(path: string, repl: Record<string, string | number> = {}): string {
    let v: any = cfg?.t;
    for (const part of path.split('.')) { v = v?.[part]; }
    let s = typeof v === 'string' ? v : path;
    for (const [k, val] of Object.entries(repl)) { s = s.split(':' + k).join(String(val)); }
    return s;
}

/** A schema text in the current language (falls back to the first configured language, then any). */
export function textOf(v: Texts | string | undefined | null): string {
    if (!v) return '';
    if (typeof v === 'string') return v;
    return v[cfg.locale] ?? v[cfg.locales?.[0] ?? 'en'] ?? v.en ?? Object.values(v)[0] ?? '';
}

/** Change the text in the current language; other languages stay. */
export function setText(v: Texts | string | undefined, value: string): Texts {
    const map: Texts = typeof v === 'object' && v ? { ...v } : (typeof v === 'string' && v ? { [cfg.locale]: v } : {});
    if (value.trim() === '') { delete map[cfg.locale]; } else { map[cfg.locale] = value; }
    return map;
}

export function outcomeLabel(o: string | undefined): string {
    if (!o) return tr('edge.otherwise');
    return cfg.catalog.outcomes[o] ?? cfg.catalog.events.find((e) => e.key === o)?.label ?? o;
}

/** Outcomes of a step that lines can follow (the server computes the same in Schema::outcomes). */
export function outcomesOf(node: PNode | undefined): string[] {
    if (!node) return [];
    const uniq = (a: string[]) => Array.from(new Set(a.filter(Boolean)));
    switch (node.type) {
        case 'task':
            return uniq([...(node.kind === 'approval' ? ['approved', 'returned', 'rejected', 'cancelled'] : ['done', 'cancelled']), ...Object.values(node.close_on ?? {})]);
        case 'wait':
            return uniq([...Object.values(node.events ?? {}), ...((node.timeout_hours ?? 0) > 0 ? ['timeout'] : [])]);
        case 'condition':
            return uniq([...(node.rules ?? []).map((r) => r.then), node.else || 'else']);
        case 'action': {
            const def = cfg.catalog.actions?.find((a) => a.key === node.action);
            return uniq([...Object.keys(def?.outcomes ?? {}), 'failed']);
        }
        case 'subprocess': {
            if (node.wait === false) return ['launched'];
            const results = cfg.catalog.processes?.find((p) => p.key === node.process)?.results ?? ['done'];
            return uniq([...results, 'cancelled', 'failed']);
        }
        default:
            return [];
    }
}

export const OUTCOME_RE = /^[a-z][a-z0-9_]{0,31}$/;

export function hoursText(h: number | undefined): string {
    const n = Number(h || 0);
    if (n <= 0) return '';
    if (n >= 24 && n % 24 === 0) return tr('units.days', { n: n / 24 });
    return tr('units.hours', { n });
}

/** CSRF token from the page (Laravel and many frameworks print <meta name="csrf-token">). */
export function csrf(): string {
    return document.head.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

export async function send(url: string, method: string, body?: unknown, headers: Record<string, string> = {}): Promise<Reply> {
    const token = csrf();
    const r = await fetch(url, {
        method, credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(token ? { 'X-CSRF-TOKEN': token } : {}), ...headers },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    let json: any = null;
    try { json = await r.json(); } catch { json = null; }
    return { status: r.status, json };
}
