import { useEffect, useRef, useState } from 'react';
import { apiFetch } from '@/api/client';
import type { Category } from './plCategories.types';
import type { Audit, Filter, Issue, Suggestions } from './audit';

type Period = { from: string; to: string };

interface AuditState {
    period?: Period;
    report: Audit | null;
    ai: Suggestions | null;
    selected: Category | null;
    status: 'idle' | 'loading' | 'error' | 'done';
    filter: Filter;
    setFilter: (filter: Filter) => void;
    hidden: Issue[];
    hide: (item: Issue) => void;
    panel: React.RefObject<HTMLElement>;
    close: () => void;
    run: (category: Category | null, duplicates?: boolean, period?: Period) => Promise<void>;
    suggest: (poll?: boolean) => Promise<void>;
}

export function useAudit(csrfToken: string, items: readonly Category[]): AuditState {
    const [report, setReport] = useState<Audit | null>(null);
    const [ai, setAi] = useState<Suggestions | null>(null);
    const [selected, setSelected] = useState<Category | null>(null);
    const [filter, setFilter] = useState<Filter>('all');
    const [hidden, setHidden] = useState<Issue[]>([]);
    const [status, setStatus] = useState<'idle' | 'loading' | 'error' | 'done'>('idle');
    const pending = useRef<AbortController | null>(null);
    const panel = useRef<HTMLElement>(null);
    const [period, setPeriod] = useState<Period>();

    function close(): void {
        pending.current?.abort();
        setStatus('idle');
        setReport(null);
        setAi(null);
        setHidden([]);
    }

    useEffect(() => {
        close();
        return () => pending.current?.abort();
    }, [items]);

    async function run(category: Category | null, duplicates = false, range?: Period): Promise<void> {
        close();
        setSelected(category);
        setPeriod(range);
        setFilter(duplicates ? 'duplicates' : 'all');
        setStatus('loading');
        const controller = new AbortController();
        pending.current = controller;
        const { signal } = controller;
        requestAnimationFrame(() => { if (!signal.aborted) panel.current?.focus(); });
        try {
            const result = await apiFetch<Audit>('/pl-categories/assistant/' + (range ? 'usage' : category ? 'explain' : 'audit'), {
                method: 'POST', signal, csrfToken, body: range ?? { id: category?.id ?? '' },
            });
            if (signal.aborted) return;
            setReport(result);
            setStatus('done');
            if (duplicates) void suggest();
        } catch {
            if (!signal.aborted) setStatus('error');
        }
    }

    async function suggest(poll = false): Promise<void> {
        const signal = pending.current?.signal;
        if (!signal || signal.aborted) return;
        setAi({ state: 'pending', checked: 0, total: items.length });
        try {
            const result = await apiFetch<Suggestions>('/pl-categories/assistant/' + (poll ? 'status' : 'duplicates'), {
                method: 'POST', csrfToken, signal, body: {},
            });
            if (signal.aborted) return;
            setAi(result);
            if (result.state === 'pending') {
                const timer = window.setTimeout(() => { if (!signal.aborted) void suggest(true); }, 15000);
                signal.addEventListener('abort', () => window.clearTimeout(timer), { once: true });
            }
        } catch {
            if (!signal.aborted) setAi({ state: 'failed', checked: 0, total: items.length });
        }
    }

    return { period, report, selected, status, ai, filter, setFilter, hidden, panel, close, run, suggest,
        hide: (item: Issue) => setHidden((previous) => [...previous, item]) };
}
