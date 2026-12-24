/** Строки отчёта идут в порядке обхода дерева: потомки — сразу за родителем, глубже по `level`. */
interface TreeRow {
    id: string;
    level: number;
}

export interface VisibleRow<T> {
    row: T;
    hasChildren: boolean;
}

/** Корневые статьи и прямые потомки раскрытых. */
export function visibleRows<T extends TreeRow>(rows: readonly T[], expanded: ReadonlySet<string>): VisibleRow<T>[] {
    const visible: VisibleRow<T>[] = [];
    let collapsedLevel = Infinity;
    rows.forEach((row, index) => {
        if (row.level > collapsedLevel) {
            return;
        }
        const hasChildren = (rows[index + 1]?.level ?? 0) > row.level;
        collapsedLevel = hasChildren && !expanded.has(row.id) ? row.level : Infinity;
        visible.push({ row, hasChildren });
    });

    return visible;
}

/** Раскрыть статью на один уровень либо свернуть её вместе со всей веткой. */
export function toggleRow(rows: readonly TreeRow[], expanded: ReadonlySet<string>, id: string): ReadonlySet<string> {
    const next = new Set(expanded);
    if (!next.delete(id)) {
        return next.add(id);
    }
    const start = rows.findIndex((row) => row.id === id);
    for (let i = start + 1; i < rows.length && rows[i].level > rows[start].level; i++) {
        next.delete(rows[i].id);
    }

    return next;
}

/** Для «Развернуть все» учитываем и ветки внутри свёрнутых статей. */
export function branchIds(rows: readonly TreeRow[]): string[] {
    return rows.filter((row, index) => (rows[index + 1]?.level ?? 0) > row.level).map(row => row.id);
}
