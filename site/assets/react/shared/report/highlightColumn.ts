import type { PointerEvent } from 'react';

export const columnHover = {
    onPointerOver(event: PointerEvent<HTMLTableElement>): void {
        const cell = event.target instanceof Element ? event.target.closest('td, th') : null;
        if (cell instanceof HTMLTableCellElement && event.pointerType === 'mouse') {
            // В шапке из двух строк номер ячейки не равен номеру столбца.
            const merged = (event.currentTarget.tHead?.rows.length ?? 0) > 1 && cell.closest('thead') !== null;
            highlightColumn(event.currentTarget, merged ? -1 : cell.cellIndex);
        }
    },
    onPointerLeave(event: PointerEvent<HTMLTableElement>): void {
        highlightColumn(event.currentTarget, -1);
    },
};

// Фон col проходит через прозрачные ячейки. Движение мыши не перерисовывает дерево React.
function highlightColumn(table: HTMLTableElement, index: number): void {
    const current = table.querySelector('.report-highlight');
    const next = index > 0 ? table.querySelector('colgroup')?.children[index] : null;
    if (current === next) return;
    current?.classList.remove('report-highlight');
    next?.classList.add('report-highlight');
}
