// Shared by the designer and the run view: the kind of a step, auto layout.
import type { Graph, PNode } from './types';

export const kindOf = (n: PNode) => (n.type === 'task' && n.kind === 'approval' ? 'approval' : n.type);

/** Layers by distance from "Start" — the "Arrange steps" button (and schemas without positions in the run view). */
export function layout(graph: Graph): Graph {
    const start = Object.keys(graph.nodes).find((id) => graph.nodes[id].type === 'start');
    const depth: Record<string, number> = {};
    if (start) {
        depth[start] = 0;
        const queue = [start];
        while (queue.length) {
            const id = queue.shift()!;
            for (const e of graph.edges.filter((x) => x.from === id)) {
                if (depth[e.to] === undefined) { depth[e.to] = depth[id] + 1; queue.push(e.to); }
            }
        }
    }
    let max = Math.max(0, ...Object.values(depth));
    const rows: Record<number, string[]> = {};
    for (const id of Object.keys(graph.nodes)) {
        const d = depth[id] ?? ++max;
        (rows[d] ??= []).push(id);
    }
    const nodes = { ...graph.nodes };
    for (const [d, ids] of Object.entries(rows)) {
        ids.forEach((id, i) => { nodes[id] = { ...nodes[id], ui: { x: (i - (ids.length - 1) / 2) * 260, y: Number(d) * 140 } }; });
    }
    return { ...graph, nodes };
}
