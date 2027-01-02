import { matches, visibleRows } from '../category-tree/tree';

export interface ReferenceItem {
    id: string;
    name?: string;
    label?: string;
    parentId?: string | null;
    level?: number;
    code?: string | null;
    hint?: string | null;
    aside?: string;
    section?: string;
    path?: string;
    selectable?: boolean;
    disabled?: boolean;
    disabledReason?: string;
    archived?: boolean;
}

export function indexItems(items: readonly ReferenceItem[]) {
    const ids = new Set(items.map((i) => i.id));
    const levels: string[] = [];
    const nodes = items.map((i) => {
        const level = i.level ?? 1;
        levels[level] = i.id;
        const parent = i.parentId ?? (level > 1 ? levels[level - 1] : null);
        const name = i.name ?? i.label ?? i.id;
        return {
            ...i,
            label: name,
            name,
            parentId: parent && ids.has(parent) ? parent : null,
            code: i.code ?? null,
            selectable: i.selectable !== false && !i.disabled && !i.disabledReason && !i.archived,
        };
    });
    const byId = new Map(nodes.map((i) => [i.id, i]));
    const all = nodes.map((i) => {
        const parents: string[] = [];
        for (let p = i.parentId; p && !parents.includes(p); p = byId.get(p)?.parentId ?? null) parents.unshift(p);
        return { ...i, parents, path: i.path ?? parents.map((id) => byId.get(id)?.name).join(' › ') };
    });
    const map = new Map(all.map((i) => [i.id, i]));
    const groups = new Set(all.flatMap((i) => (i.parentId ? [i.parentId] : [])));
    return { all, map, groups };
}

export type Index = ReturnType<typeof indexItems>;
export type Node = Index['all'][number];

export function rowsFor(data: Index, open: ReadonlySet<string>, query: string) {
    if (!query) return visibleRows(data.all, open, '');
    return data.all
        .filter((item) => matches({ ...item, code: [item.code, item.hint, item.path].join(' ') }, query))
        .map((item) => ({ item, depth: 0, childCount: 0, open: false, hit: true, first: false, last: false }));
}

export function leaves(data: Index, id: string): string[] {
    if (!data.groups.has(id)) return [id];
    return data.all.filter((i) => i.selectable && !data.groups.has(i.id) && i.parents.includes(id)).map((i) => i.id);
}

export function toggleSelection(data: Index, selected: readonly string[], id: string, includeDescendants = false): string[] {
    if (includeDescendants) {
        // У родителя есть собственное значение. Набор всех детей не заменяет его.
        const current = new Set(selected);
        if (data.map.get(id)?.parents.some(parent => current.has(parent))) return [...selected];
        if (!current.delete(id)) current.add(id);
        return [...current].filter(key => !data.map.get(key)?.parents.includes(id));
    }
    const next = new Set(selected.flatMap((key) => leaves(data, key)));
    const part = leaves(data, id);
    const remove = part.every((key) => next.has(key));
    for (const key of part) {
        if (remove) next.delete(key);
        else next.add(key);
    }
    return compactSelection(data, next);
}

export function compactSelection(data: Index, next: ReadonlySet<string>): string[] {
    const result = new Set(next);
    for (const item of data.all) {
        if (!item.selectable || !data.groups.has(item.id)) continue;
        const children = leaves(data, item.id);
        if (!children.length || !children.every((key) => next.has(key))) continue;
        for (const child of children) result.delete(child);
        result.add(item.id);
    }
    for (const key of result) {
        if (data.map.get(key)?.parents.some((parent) => result.has(parent))) result.delete(key);
    }
    return [...result];
}

export function recentIds(key: string, id?: string): string[] {
    try {
        const scope = document.querySelector<HTMLElement>('[data-page-company]')?.dataset;
        if (!scope?.pageUser || !scope.pageCompany) return [];
        const name = ['reference', scope.pageUser, scope.pageCompany, key].join(':');
        const parsed: unknown = JSON.parse(localStorage.getItem(name) ?? '[]');
        const ids = Array.isArray(parsed) ? parsed.filter((value): value is string => typeof value === 'string') : [];
        if (id) localStorage.setItem(name, JSON.stringify([id, ...ids.filter((v) => v !== id)].slice(0, 5)));
        return ids.slice(0, 5);
    } catch {
        return [];
    }
}
