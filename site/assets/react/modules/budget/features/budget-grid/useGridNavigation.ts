import { useCallback, useEffect, useState } from 'react';
import type { BudgetGridRow, CellPosition } from './budget-grid.types';
import type { VisibleRow } from './grid-logic';

export interface GridNavigation {
    active: CellPosition | null;
    setActive: (position: CellPosition | null, scroll?: boolean) => void;
    focusGrid: () => void;
    move: (position: CellPosition, rowDelta: number, colDelta: number) => CellPosition;
    rowAt: (position: CellPosition) => BudgetGridRow | undefined;
}

export function useGridNavigation(rows: VisibleRow[], months: string[], viewport: HTMLDivElement | null): GridNavigation {
    /** Выделение держится за статью, а не за номер строки: при обновлении сетки строки сдвигаются. */
    const [activeCell, setActiveCell] = useState<{ rowId: string; col: number; scroll: boolean } | null>(null);
    const rowAt = (position: CellPosition): BudgetGridRow | undefined => rows[position.row]?.row;
    const activeRow = activeCell === null ? -1 : rows.findIndex((visible) => visible.row.id === activeCell.rowId);
    const active: CellPosition | null = activeCell === null || activeRow < 0 ? null : { row: activeRow, col: activeCell.col };
    const activeCol = active?.col ?? -1;
    const scrollToActive = activeCell?.scroll === true;
    /** `scroll` — показать ячейку целиком. От мыши нельзя: строка уехала бы между нажатиями двойного клика. */
    const setActive = (position: CellPosition | null, scroll = true): void => {
        const row = position === null ? undefined : rowAt(position);
        setActiveCell(position === null || row === undefined ? null : { rowId: row.id, col: position.col, scroll });
    };
    // Активная ячейка остаётся видимой при перемещении клавиатурой.
    useEffect(() => {
        if (activeRow < 0 || !scrollToActive) {
            return;
        }
        const row = viewport?.querySelector(`tbody tr:nth-child(${activeRow + 1})`);
        const article = row?.querySelector<HTMLElement>('td');
        if (viewport && article) {
            // Статья закреплена и меняет ширину: ячейка не должна остаться под ней.
            viewport.style.scrollPaddingLeft = `${article.offsetWidth}px`;
        }
        row?.querySelector(`td:nth-child(${activeCol + 2})`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [viewport, activeRow, activeCol, scrollToActive]);

    const focusGrid = (): void => {
        viewport?.focus({ preventScroll: true });
    };

    const move = useCallback((position: CellPosition, rowDelta: number, colDelta: number): CellPosition => {
        const row = Math.min(Math.max(position.row + rowDelta, 0), Math.max(rows.length - 1, 0));
        const col = Math.min(Math.max(position.col + colDelta, 0), Math.max(months.length - 1, 0));

        return { row, col };
    }, [rows.length, months.length]);

    return { active, setActive, focusGrid, move, rowAt };
}
