// Flow Designer — types of the schema and of the configs the server prints into the page (FlowDesigner\Designer\DesignerConfig).
export type Texts = Record<string, string>;

/** "Who": built-in actor / subject / users plus the selectors your application declares in the Catalog. */
export type Who = { actor?: boolean; subject?: boolean; users?: string[]; [selector: string]: string | boolean | string[] | undefined };

export type NodeType = 'start' | 'task' | 'wait' | 'timer' | 'condition' | 'parallel' | 'join' | 'notify' | 'subprocess' | 'action' | 'end';
export type Rule = { if: [string, string, any]; then: string };
export type PNode = {
    type: NodeType; name?: Texts | string; ui?: { x: number; y: number };
    kind?: 'task' | 'approval'; title?: Texts | string; description?: Texts | string; assignee?: Who; fallback?: Who;
    priority?: number; due_hours?: number; url?: string; checklist?: (Texts | string)[];
    escalate?: { after_hours: number; to: Who }; close_on?: Record<string, string>;
    events?: Record<string, string>; timeout_hours?: number;
    hours?: number; days?: number;
    rules?: Rule[]; else?: string;
    to?: Who; body?: Texts | string; channels?: string[];
    result?: string;
    process?: string; wait?: boolean;
    action?: string; params?: Record<string, string | number | boolean | null>; retries?: number; retry_minutes?: number; on_fail?: 'task' | 'line';
};
export type PEdge = { from: string; to: string; on?: string };
export type Graph = { nodes: Record<string, PNode>; edges: PEdge[] };
export type Problem = { code: string; node: string | null };

export type ActionParam = {
    name: string; type: 'select' | 'text' | 'textarea' | 'number' | 'bool'; label: string; help?: string; required?: boolean;
    options?: { value: string; label: string }[]; default?: string | number | boolean | null; placeholder?: string;
};
export type ActionDef = { key: string; module?: string; title: string; description?: string; outcomes: Record<string, string>; params: ActionParam[] };

export type Selector = {
    key: string; type: 'select' | 'flag'; label: string; short: string | null; queue: boolean;
    options: { value: string; label: string }[];
};

export type Catalog = {
    events: { key: string; label: string }[];
    anyEvent?: boolean;
    selectors: Selector[];
    channels: { key: string; label: string }[];
    outcomes: Record<string, string>;
    operators: Record<string, string>;
    paths: string[];
    processes: { key: string; label: string; results: string[] }[];
    actions: ActionDef[];
};

export type Person = { id: string; name: string };

export type Config = {
    locale: string;
    locales: string[];
    revision: number;
    readOnly?: boolean;
    process: {
        key: string; name: Texts; description: Texts; trigger: { event: string; once_per_subject: boolean };
        graph: Graph; published_version: number | null; updated: string | null; updated_by: string | null;
    };
    catalog: Catalog;
    urls: { save?: string; publish?: string; discard?: string; back?: string; people?: string };
    /** HTTP methods of the urls (default: POST for all). */
    methods?: { save?: string; publish?: string; discard?: string };
    /** Extra headers sent with save/publish/discard/people requests (CSRF token…). */
    headers?: Record<string, string>;
    /** Default "who" for new steps. */
    defaults?: { assignee?: Who; notify_to?: Who; escalate_to?: Who };
    t: any;
    extra?: any;
};

export type Reply = { status: number; json: any };

/** Callbacks instead of URLs — when you talk to your server yourself (GraphQL, websockets, a framework client…). */
export type DesignerOptions = {
    save?: (payload: { revision: number; force: boolean; name: Texts; description: Texts; trigger: Config['process']['trigger']; graph: Graph }) => Promise<Reply>;
    publish?: () => Promise<Reply>;
    discard?: () => Promise<Reply>;
    searchPeople?: (query: string, ids: string[]) => Promise<Person[]>;
    /** After a successful publish (default: go to json.redirect or urls.back). */
    onPublished?: (json: any) => void;
    /** After discarding the draft (default: go to json.redirect or urls.back). */
    onDiscarded?: (json: any) => void;
    /** Every change of the graph (for your own previews). */
    onChange?: (graph: Graph) => void;
};

export type RunState = 'done' | 'active' | 'todo' | 'failed' | 'cancelled';
export type RunConfig = {
    locale: string;
    graph: Graph;
    map: {
        nodes: Record<string, { state: RunState; line: string; escalated: boolean }>;
        traversed: number[];
        labels: Record<string, string>;
        current: { node: string; name: string; type: string; line: string; escalated: boolean; child: string | null; retry: boolean; error: string | null }[];
        done: number; total: number; status: string; status_label: string; result: string | null;
    };
    paused?: boolean;
    urls?: Record<string, string>;
    headers?: Record<string, string>;
    t: any;
};
