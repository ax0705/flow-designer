// Icons of step types.
import React from 'react';

const ICONS: Record<string, React.ReactNode> = {
    start: <path d="M8 5v14l11-7z" />,
    end: <path d="M7 7h10v10H7z" />,
    task: <><circle cx="12" cy="8" r="4" /><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1" /></>,
    approval: <><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z" /><path d="m9 12 2 2 4-4" /></>,
    notify: <><path d="M6 8a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8" /><path d="M10 20a2 2 0 0 0 4 0" /></>,
    condition: <><path d="M9.2 9a3 3 0 0 1 5.6 1.2c0 2-3 2.8-3 4.3" /><path d="M12 18h.01" /></>,
    parallel: <path d="M12 5v14M5 12h14" />,
    join: <path d="M6 6l6 6 6-6M12 12v7" />,
    wait: <><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" /></>,
    timer: <><path d="M10 2h4M12 14l3-3" /><circle cx="12" cy="14" r="8" /></>,
    action: <path d="M13 2 4 14h7l-1 8 9-12h-7z" />,
    subprocess: <><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M8 12h8M13 9l3 3-3 3" /></>,
};

export function Icon({ name }: { name: string }) {
    return <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{ICONS[name] ?? ICONS.task}</svg>;
}

