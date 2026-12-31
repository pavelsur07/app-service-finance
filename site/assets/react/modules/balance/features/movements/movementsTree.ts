import { matches, visibleRows } from '@/react/shared/category-tree/tree';
import type { TreeItem, TreeRow } from '@/react/shared/category-tree/tree';
import type { Movements, MovementsRow, Turnover } from './movements.types';

export type MovementsNode = TreeItem & MovementsRow;

export interface MovementsSection {
    side: 'asset' | 'passive';
    name: string;
    amounts: Turnover;
    rows: TreeRow<MovementsNode>[];
}

/** Обороты без зачёта: счёт с равными увеличением и уменьшением двигался. */
export const isMoved = ({ increase, decrease }: Turnover): boolean => increase !== '0' || decrease !== '0';

/** Счета с движениями (или все) и группы, в которых они есть. */
export function shownNodes(rows: readonly MovementsRow[], all: boolean): MovementsNode[] {
    const parents = new Map(rows.map(({ id, parentId }) => [id, parentId]));
    const used = new Set<string>();
    for (const row of rows) {
        if (row.kind === 'account' && (all || isMoved(row.amounts))) {
            for (let id: string | null = row.id; id !== null && !used.has(id); id = parents.get(id) ?? null) {
                used.add(id);
            }
        }
    }

    return rows.filter(({ id }) => used.has(id)).map((row) => ({ ...row, code: null }));
}

/** Стороны с их строками; суммы сторон и групп — серверные, по всем счетам. Сторона без строк не выводится. */
export function sections({ asset, passive }: Pick<Movements, 'asset' | 'passive'>, nodes: readonly MovementsNode[], closed: ReadonlySet<string>): MovementsSection[] {
    const open = new Set(nodes.filter(({ id }) => !closed.has(id)).map(({ id }) => id));

    return [
        { side: 'asset' as const, name: 'Актив', amounts: asset },
        { side: 'passive' as const, name: 'Пассив', amounts: passive },
    ].map((section) => ({ ...section, rows: visibleRows(nodes.filter(({ type }) => type === section.side), open, '') })).filter(({ rows }) => rows.length > 0);
}

/** Поиск среди всех счетов по названию счёта и статьи: плоский список. */
export function foundRows(rows: readonly MovementsRow[], query: string): TreeRow<MovementsNode>[] {
    return rows
        .filter((row) => row.kind === 'account' && matches({ ...row, code: row.articleName }, query))
        .map((row, index, list) => ({ item: { ...row, code: null }, depth: 0, childCount: 0, open: false, hit: true, first: index === 0, last: index === list.length - 1 }));
}
