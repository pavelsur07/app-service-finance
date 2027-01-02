import { addAmounts, inputToStored, parseAmountInput } from './amount';
import type { BudgetGridRow, CellPosition, PendingCell, RejectedCell, SelectedPair } from './budget-grid.types';

export interface VisibleRow<T = BudgetGridRow> {
    row: T;
    hasChildren: boolean;
    collapsed: boolean;
}

/** Строки с учётом свёрнутых групп: потомки — строки ниже с уровнем больше, до первой не глубже. */
export function visibleRows<T extends { id: string; level: number }>(rows: T[], collapsed: ReadonlySet<string>): VisibleRow<T>[] {
    const result: VisibleRow<T>[] = [];
    let hideDeeperThan: number | null = null;
    rows.forEach((row, index) => {
        if (hideDeeperThan !== null && row.level > hideDeeperThan) {
            return;
        }
        hideDeeperThan = null;
        const hasChildren = (rows[index + 1]?.level ?? 0) > row.level;
        const isCollapsed = hasChildren && collapsed.has(row.id);
        if (isCollapsed) {
            hideDeeperThan = row.level;
        }
        result.push({ row, hasChildren, collapsed: isCollapsed });
    });

    return result;
}

export interface PastedCell {
    row: BudgetGridRow;
    month: string;
    /** Сумма в знаке отчёта (расход — с минусом). */
    amount: string;
}

export interface PastePlan {
    cells: PastedCell[];
    skipped: number;
}

/**
 * Вставка из Excel (BUDGET-SPEC §5, `planPaste` пакета): с ячейки `start` по видимым строкам и
 * месяцам. Нередактируемые ячейки, нечисловые и пустые значения пропускаются (пустая не
 * очищает) и считаются; выходящее за последнюю строку или декабрь отбрасывается без счёта.
 */
export function planPaste(
    text: string,
    start: CellPosition,
    rows: BudgetGridRow[],
    months: string[],
    editable: (position: CellPosition) => boolean,
): PastePlan {
    const lines = text.replace(/\r/g, '').split('\n');
    while (lines.length > 0 && lines[lines.length - 1] === '') {
        lines.pop();
    }
    const cells: PastedCell[] = [];
    let skipped = 0;
    lines.forEach((line, lineIndex) => {
        const row = rows[start.row + lineIndex];
        if (row === undefined) {
            return;
        }
        line.split('\t').forEach((value, valueIndex) => {
            const position = { row: start.row + lineIndex, col: start.col + valueIndex };
            const month = months[position.col];
            if (month === undefined) {
                return;
            }
            const parsed = value.trim() === '' ? null : parseAmountInput(value);
            if (parsed === null || !editable(position)) {
                skipped += 1;

                return;
            }
            cells.push({ row, month, amount: inputToStored(parsed, row.flow) });
        });
    });

    return { cells, skipped };
}

export const pendingKey = (cell: PendingCell): string =>
    `${cell.rowId}|${cell.month}|${cell.projectDirectionId}|${cell.responsibilityCenterId}`;

/** Ввод, который не записали в ячейку: сумма, а если это не число — текст как есть. */
export function lostInput(row: BudgetGridRow, month: string, text: string, pair: SelectedPair): RejectedCell {
    const amount = parseAmountInput(text);

    return {
        rowId: row.id,
        month,
        amount: inputToStored(amount ?? '0', row.flow),
        comment: null,
        projectDirectionId: pair.projectDirectionId,
        responsibilityCenterId: pair.responsibilityCenterId,
        name: row.name,
        flow: row.flow,
        ...(amount === null ? { rawText: text.trim() } : {}),
    };
}

/** Комментарий поверх ещё не подтверждённой суммы: вместе с ним уходит и её правка. */
export function mergePending(current: PendingCell | undefined, next: PendingCell): PendingCell {
    if (current === undefined) {
        return next;
    }

    return {
        ...next,
        ...(next.commentOnly === true && current.commentOnly !== true ? { commentOnly: false, seq: current.seq } : {}),
        ...(next.comment === null && current.commentDeleted === true ? { commentDeleted: true } : {}),
    };
}

const seqOf = (cell: PendingCell): number => cell.seq ?? 0;

/** Добавить в список несохранённого: новая правка заменяет в ячейке только то, что в ней меняли. */
export function mergeRejected(current: RejectedCell[], added: RejectedCell[]): RejectedCell[] {
    const next = new Map(current.map((cell) => [pendingKey(cell), cell]));
    for (const cell of added) {
        const before = next.get(pendingKey(cell));
        if (before !== undefined && cell.commentOnly !== true && seqOf(before) > seqOf(cell)) {
            // Отклонили сумму, поверх которой уже ввели другое: от неё нужен только комментарий.
            const own = cell.comment !== null || cell.commentDeleted === true ? cell : before;
            next.set(pendingKey(cell), { ...before, comment: own.comment, commentDeleted: own.commentDeleted, inputOnly: cell.inputOnly });
            continue;
        }
        next.set(pendingKey(cell), before !== undefined && cell.commentOnly === true
            ? { ...before, comment: cell.comment, commentDeleted: cell.commentDeleted, inputOnly: cell.inputOnly }
            : {
                ...cell,
                comment: cell.commentDeleted === true ? null : cell.comment ?? before?.comment ?? null,
                ...(before?.commentDeleted === true ? { commentDeleted: cell.comment === null } : {}),
            });
    }

    return [...next.values()];
}

/** Список несохранённого после удачной записи: уходит только то, что записали, — сумма, комментарий или оба. */
export function settleRejected(rejected: RejectedCell[], saved: PendingCell[]): RejectedCell[] {
    const byKey = new Map(saved.map((cell) => [pendingKey(cell), cell]));

    return rejected.flatMap((cell) => {
        const written = byKey.get(pendingKey(cell));
        if (written === undefined) {
            return [cell];
        }
        const amountSaved = cell.amountSaved === true || (written.commentOnly !== true && seqOf(written) >= seqOf(cell))
            || (cell.rawText === undefined && addAmounts([cell.amount]) === addAmounts([written.amount]));
        const comment = cell.comment === written.comment ? null : cell.comment;
        const deleting = cell.commentDeleted === true && written.comment !== null;
        const rest = { ...cell, comment, ...(cell.commentDeleted === undefined ? {} : { commentDeleted: deleting }) };
        if (!amountSaved) {
            return [rest];
        }

        return comment === null && !deleting ? [] : [{ ...rest, amountSaved }];
    });
}

/**
 * Правки к статьям, которые по свежей сетке их пары править нельзя (появилось правило, статьи нет).
 * `known` — строки прежней сетки: из них название пропавшей статьи.
 */
export function rejectedCells(cells: PendingCell[], grids: { pair: SelectedPair; rows: BudgetGridRow[] }[], known: BudgetGridRow[] = []): RejectedCell[] {
    return cells.flatMap((cell) => {
        const grid = grids.find(({ pair }) => pair.projectDirectionId === cell.projectDirectionId && pair.responsibilityCenterId === cell.responsibilityCenterId);
        const row = grid?.rows.find((candidate) => candidate.id === cell.rowId);
        if (grid === undefined || row?.editable === true) {
            return [];
        }

        const described = row ?? known.find((candidate) => candidate.id === cell.rowId);

        return [{ ...cell, name: described?.name ?? 'статья', flow: described?.flow ?? 'none', ...(cell.commentOnly === true ? { amountSaved: true } : {}) }];
    });
}

export const MONTH_NAMES = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

export function pendingCell(row: BudgetGridRow, month: string, amount: string, pair: SelectedPair): PendingCell {
    return {
        rowId: row.id, month, amount, comment: row.comments[month] ?? null,
        projectDirectionId: pair.projectDirectionId, responsibilityCenterId: pair.responsibilityCenterId,
    };
}
