interface Branch {
    id?: string | null;
    parent?: string | null;
}

/** Сервер отдаёт строки в порядке обхода дерева, родитель всегда перед потомками. */
export function toggleBranch(rows: readonly Branch[], expanded: ReadonlySet<string>, id: string): Set<string> {
    const next = new Set(expanded);
    if (next.delete(id)) {
        const collapsed = new Set([id]);
        for (const row of rows) {
            if (row.id && row.parent && collapsed.has(row.parent)) {
                collapsed.add(row.id);
                next.delete(row.id);
            }
        }
    } else {
        next.add(id);
    }

    return next;
}
