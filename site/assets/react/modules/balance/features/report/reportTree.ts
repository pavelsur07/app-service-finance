import { visibleRows } from '@/react/shared/category-tree/tree';
import type { TreeItem, TreeRow } from '@/react/shared/category-tree/tree';
import type { Report, ReportRow } from './report.types';

/** Статья отчёта с остатками в минимальных единицах. */
export interface ReportNode extends TreeItem {
    side: ReportRow['type'];
    now: bigint;
    /** null — на дату сравнения данных нет. */
    was: bigint | null;
}

export interface ReportSection {
    side: ReportRow['type'];
    name: string;
    now: bigint;
    was: bigint | null;
    rows: TreeRow<ReportNode>[];
}

const optional = (minor: string | null | undefined): bigint | null => (minor === null || minor === undefined ? null : BigInt(minor));

export const toNodes = (rows: readonly ReportRow[]): ReportNode[] => rows.map((row) => ({
    id: row.id,
    parentId: row.parentId,
    name: row.name,
    code: null,
    side: row.type,
    now: BigInt(row.amount),
    was: optional(row.compareAmount),
}));

/** Без нулевых на обе даты. Нулевая группа остаётся, если внутри есть ненулевая статья. */
export function withoutZero(nodes: readonly ReportNode[]): ReportNode[] {
    const kept = new Set<string>();
    // Группа идёт раньше вложенных, поэтому обход с конца.
    [...nodes].reverse().forEach((node) => {
        if (kept.has(node.id) || node.now !== 0n || (node.was ?? 0n) !== 0n) {
            kept.add(node.id);
            if (node.parentId !== null) {
                kept.add(node.parentId);
            }
        }
    });

    return nodes.filter((node) => kept.has(node.id));
}

/** Остаток минус остаток на дату сравнения; null — изменения нет или сравнивать не с чем. */
export const changeOf = ({ now, was }: Pick<ReportNode, 'now' | 'was'>): bigint | null => (was === null || now === was ? null : now - was);

/** Секции «Актив» и «Пассив»: итоги — серверные, скрытие строк на них не влияет. */
export function sections(report: Pick<Report, 'asset' | 'passive' | 'compare'>, nodes: readonly ReportNode[], open: ReadonlySet<string>): ReportSection[] {
    const section = (side: ReportSection['side'], name: string, now: string, was: string | null | undefined): ReportSection => ({
        side, name, now: BigInt(now), was: optional(was), rows: visibleRows(nodes.filter((node) => node.side === side), open, ''),
    });

    return [
        section('asset', 'Актив', report.asset, report.compare?.asset),
        section('passive', 'Пассив', report.passive, report.compare?.passive),
    ];
}
