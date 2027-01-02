import { useState, type ClipboardEvent } from 'react';
import type { BudgetGridViewProps } from './BudgetGridView';
import type { SelectedPair, PendingCell } from './budget-grid.types';
import { pendingCell, planPaste } from './grid-logic';
import { plural } from './fill-logic';

interface ClipboardOptions extends Pick<BudgetGridViewProps, 'rows' | 'months' | 'active'> {
    enabled: boolean;
    pair: SelectedPair | null;
    clearInvalid: (key: string) => void;
    setCells: (cells: PendingCell[]) => void;
}

export function useGridClipboard({ rows, months, active, enabled, pair, clearInvalid, setCells }: ClipboardOptions):
    Pick<BudgetGridViewProps, 'onPaste' | 'pasteMessage'> {
    const [pasteMessage, setPasteMessage] = useState<string | null>(null);
    const onPaste = (event: ClipboardEvent<HTMLDivElement>): void => {
        if (!enabled || active === null || pair === null) {
            return;
        }
        const text = event.clipboardData.getData('text/plain');
        if (text === '') {
            return;
        }
        event.preventDefault();
        const plan = planPaste(text, active, rows.map(({ row }) => row), months, pos => rows[pos.row]?.row.editable ?? false);
        const cells = plan.cells.map(({ row, month, amount }) => pendingCell(row, month, amount, pair));
        const skipped = plan.skipped;
        // Вставленное значение заменяет ошибочный ввод — пометка ошибки снимается.
        for (const cell of plan.cells) {
            clearInvalid(`${cell.row.id}|${cell.month}`);
        }
        setCells(cells);
        setPasteMessage(`Вставлено ${cells.length} ${plural(cells.length, 'ячейка', 'ячейки', 'ячеек')}, пропущено ${skipped}.`);
    };

    return { onPaste, pasteMessage };
}
