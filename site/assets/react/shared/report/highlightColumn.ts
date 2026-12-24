import type { PointerEvent } from 'react';

export const columnHover = {
    onPointerOver(event: PointerEvent<HTMLTableElement>): void {
        const cell = event.target instanceof Element ? event.target.closest('td, th') : null;
        if (cell instanceof HTMLTableCellElement && event.pointerType === 'mouse') {
            highlightColumn(event.currentTarget, cell.cellIndex);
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
