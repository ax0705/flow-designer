// Flow Designer — browser bundle (dist/flow-designer.js + .css).
//
// Auto mount: the page has
//   <div id="flow-designer"></div><script type="application/json" id="flow-designer-config">{…}</script>   → the designer
//   <div id="flow-run"></div><script type="application/json" id="flow-run-config">{…}</script>             → the run view
// (any element with data-flow-designer / data-flow-run and data-config="<id of the JSON script>" works too).
//
// Manual mount: FlowDesigner.mountDesigner(element, config, options) / FlowDesigner.mountRun(element, config).
// One designer per page (the configuration is kept in a module variable).
import React from 'react';
import { createRoot, type Root } from 'react-dom/client';
import '@xyflow/react/dist/style.css';
import './designer.css';
import Designer from './Designer';
import RunView from './RunView';
import { setConfig } from './util';
import { setOptions } from './options';
import type { Config, DesignerOptions, RunConfig } from './types';

const roots = new WeakMap<Element, Root>();

function render(el: Element, node: React.ReactNode) {
    let root = roots.get(el);
    if (!root) { root = createRoot(el); roots.set(el, root); }
    root.render(<React.StrictMode>{node}</React.StrictMode>);
    return { unmount: () => { root!.unmount(); roots.delete(el); } };
}

export function mountDesigner(el: Element, cfg: Config, options: DesignerOptions = {}) {
    setConfig(cfg);
    setOptions(options);
    el.setAttribute('autocomplete', 'off');
    return render(el, <Designer cfg={cfg} />);
}

export function mountRun(el: Element, cfg: RunConfig) {
    // The run view needs only the locale and texts.
    setConfig({ locale: cfg.locale, locales: [cfg.locale], t: cfg.t, catalog: { outcomes: {}, events: [], selectors: [], channels: [], operators: {}, paths: [], processes: [], actions: [] } } as unknown as Config);
    return render(el, <RunView cfg={cfg} />);
}

function readConfig(el: Element, fallbackId: string): any {
    const id = el.getAttribute('data-config') || fallbackId;
    const raw = document.getElementById(id)?.textContent;
    return raw ? JSON.parse(raw) : null;
}

export function boot() {
    document.querySelectorAll('[data-flow-run], #flow-run').forEach((el) => {
        if (roots.has(el)) return;
        const cfg = readConfig(el, 'flow-run-config');
        if (cfg) mountRun(el, cfg);
    });
    const designer = document.querySelector('[data-flow-designer], #flow-designer');
    if (designer && !roots.has(designer)) {
        const cfg = readConfig(designer, 'flow-designer-config');
        if (cfg) mountDesigner(designer, cfg);
    }
}

export const version = '1.0.0';

if (typeof document !== 'undefined' && !(window as any).FlowDesignerManual) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
}
