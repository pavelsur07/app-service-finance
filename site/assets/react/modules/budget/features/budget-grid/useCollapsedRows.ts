import { useMemo, useState } from 'react';
import { visibleRows, type VisibleRow } from './grid-logic';
import type { BudgetGridRow } from './budget-grid.types';

const COLLAPSED_STORAGE_KEY = 'vf.budget.collapsed';
function readCollapsed(): Set<string> {
    try {
        const raw = window.localStorage.getItem(COLLAPSED_STORAGE_KEY);
        const parsed: unknown = raw === null ? [] : JSON.parse(raw);

        return new Set(Array.isArray(parsed) ? parsed.filter((id): id is string => typeof id === 'string') : []);
    } catch {
        return new Set();
    }
}

function writeCollapsed(ids: Set<string>): void {
    try {
        window.localStorage.setItem(COLLAPSED_STORAGE_KEY, JSON.stringify([...ids]));
    } catch {
        // Свёртка — удобство: без хранилища просто не запоминается.
    }
}

interface CollapsedRows {
    rows: VisibleRow[];
    canExpand: boolean;
    allExpanded: boolean;
    toggle: (id: string) => void;
    toggleAll: () => void;
}

export function useCollapsedRows(source: BudgetGridRow[] | undefined): CollapsedRows {
    const [collapsed, setCollapsed] = useState<Set<string>>(readCollapsed);
    const rows = useMemo(() => visibleRows(source ?? [], collapsed), [source, collapsed]);
    const groups = useMemo(() => visibleRows(source ?? [], new Set())
        .filter((row) => row.hasChildren).map(({ row }) => row.id), [source]);
    const allExpanded = !groups.some((id) => collapsed.has(id));
    const collapse = (next: Set<string>): void => {
        setCollapsed(next);
        writeCollapsed(next);
    };

    const onToggle = (rowId: string): void => {
        const next = new Set(collapsed);
        if (!next.delete(rowId)) {
            next.add(rowId);
        }
        collapse(next);
    };

    return {
        rows, canExpand: groups.length > 0, allExpanded, toggle: onToggle,
        toggleAll: () => collapse(new Set(allExpanded ? groups : [])),
    };
}
