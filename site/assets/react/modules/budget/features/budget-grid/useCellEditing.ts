import { useEffect, useRef, useState, type KeyboardEvent, type MouseEvent } from 'react';
import type { BudgetGridViewProps } from './BudgetGridView';
import type { UseBudgetGridResult } from './useBudgetGrid';
import type { GridNavigation } from './useGridNavigation';
import { useGridClipboard } from './useGridClipboard';
import { lostInput, MONTH_NAMES, pendingCell } from './grid-logic';
import { inputToStored, isZero, parseAmountInput, storedToInput } from './amount';
import type { BudgetGridRow, CellPosition, RejectedCell, SelectedPair } from './budget-grid.types';
import { useCellComment } from './useCellComment';

interface EditState {
    /** Строка — на момент открытия: после обновления сетки статья может сдвинуться, место ищется по `row.id`. */
    position: CellPosition;
    row: BudgetGridRow;
    text: string;
    /** Текст поля без правки: по нему видно, вводил ли пользователь что-то. */
    initial: string;
    selectAll: boolean;
}

interface EditingOptions extends Pick<BudgetGridViewProps, 'months' | 'rows' | 'canEdit'> {
    grid: UseBudgetGridResult;
    pair: SelectedPair | null;
    navigation: GridNavigation;
}

type CellHandlers = Pick<BudgetGridViewProps,
    'editing' | 'inputRef' | 'invalidKeys' | 'inputError' | 'comment' | 'commentBlocked' | 'pasteMessage' |
    'onGridKeyDown' | 'onPaste' | 'onCellMouseDown' | 'onCellDoubleClick' | 'onCellContextMenu' |
    'onEditChange' | 'onEditKeyDown' | 'onEditBlur' | 'onCommentChange' | 'onCommentSave' | 'onCommentCancel'>;

export function useCellEditing({ grid, pair, months, rows, canEdit, navigation }: EditingOptions): {
    handlers: CellHandlers;
    leaveSlice: () => void;
} {
    const { active, setActive, move, rowAt, focusGrid } = navigation;
    const { hasPending, flushNow } = grid;
    const [editing, setEditingState] = useState<EditState | null>(null);
    /** Синхронная копия: blur приходит раньше, чем React применит setState. */
    const editingRef = useRef(editing);
    const setEditing = (value: EditState | null): void => {
        editingRef.current = value;
        setEditingState(value);
    };
    /** Нечисловой ввод выбранной пары по ячейкам: ждёт исправления. */
    const [invalid, setInvalidState] = useState<ReadonlyMap<string, RejectedCell>>(() => new Map());
    /** Синхронная копия: при смене разреза открытое поле разбирается в том же обработчике. */
    const invalidRef = useRef(invalid);
    const setInvalid = (value: ReadonlyMap<string, RejectedCell>): void => {
        invalidRef.current = value;
        setInvalidState(value);
    };
    const inputRef = useRef<HTMLInputElement>(null);
    const cellEditable = (position: CellPosition): boolean => canEdit && (rowAt(position)?.editable ?? false);
    /** Начать правку. Поверх прежних сумм нельзя, но уже открытый ввод сохраняется: его пускает `cellEditable`. */
    const canStart = (position: CellPosition): boolean => !grid.outdated && cellEditable(position);

    // Enter/F2/двойной клик выделяют значение целиком; начатый с цифры ввод продолжает её.
    useEffect(() => {
        const input = inputRef.current;
        if (input === null || editingRef.current === null) {
            return;
        }
        input.focus();
        if (editingRef.current.selectAll) {
            input.select();
        } else {
            input.setSelectionRange(input.value.length, input.value.length);
        }
    }, [editing?.row.id, editing?.position.col]);

    const clearInvalid = (key: string): void => {
        const next = new Map(invalidRef.current);
        if (next.delete(key)) {
            setInvalid(next);
        }
    };

    /** Записать ввод в ячейку; false — значение не число (ячейка помечена ошибкой). */
    const commitText = (position: CellPosition, text: string): boolean => {
        const row = rowAt(position);
        const month = months[position.col];
        if (row === undefined || month === undefined || pair === null || !cellEditable(position)) {
            return true;
        }
        const key = `${row.id}|${month}`;
        const parsed = parseAmountInput(text);
        if (parsed === null) {
            setInvalid(new Map(invalidRef.current).set(key, lostInput(row, month, text, pair)));

            return false;
        }
        clearInvalid(key);
        const stored = inputToStored(parsed, row.flow);
        const current = row.values[month] ?? '0.00';
        if (parseAmountInput(current) === parseAmountInput(stored) || (isZero(current) && isZero(stored))) {
            return true;
        }
        grid.setCells([pendingCell(row, month, stored, pair)]);

        return true;
    };

    /** Где сейчас статья открытого поля; -1 — её больше нет в сетке. */
    const editRow = (edit: EditState): number => rows.findIndex((visible) => visible.row.id === edit.row.id);

    /** Записать открытое поле. Статья или вариант стали недоступны, пока оно было открыто, — ввод уходит в список несохранённых. */
    const commitEdit = (edit: EditState): boolean => {
        const position = { row: editRow(edit), col: edit.position.col };
        const month = months[position.col];
        // Ничего не ввели: сохранять нечего, а сумма под полем могла обновиться.
        if (edit.text === edit.initial) {
            clearInvalid(`${edit.row.id}|${month}`);

            return true;
        }
        if (cellEditable(position)) {
            return commitText(position, edit.text);
        }
        if (month !== undefined && pair !== null) {
            grid.addRejected([lostInput(edit.row, month, edit.text, pair)]);
        }

        return true;
    };

    const commitEditRef = useRef(commitEdit);
    commitEditRef.current = commitEdit;

    // Статья пропала из сетки вместе с полем: blur не придёт, ввод разобрать здесь.
    const editGone = editing !== null && grid.data !== null && editRow(editing) < 0;
    useEffect(() => {
        const current = editingRef.current;
        if (editGone && current !== null) {
            setEditing(null);
            commitEditRef.current(current);
        }
    }, [editGone]);

    const startEdit = (position: CellPosition, text?: string): void => {
        const row = rowAt(position);
        const month = months[position.col];
        if (row === undefined || month === undefined || !canStart(position)) {
            return;
        }
        setActive(position);
        const initial = storedToInput(row.values[month] ?? '0', row.flow);
        setEditing({ position, row, text: text ?? initial, initial, selectAll: text === undefined });
    };

    const finishEdit = (rowDelta: number, colDelta: number): void => {
        const current = editingRef.current;
        if (current === null) {
            return;
        }
        setEditing(null);
        const ok = commitEdit(current);
        const position = { row: Math.max(editRow(current), 0), col: current.position.col };
        setActive(ok ? move(position, rowDelta, colDelta) : position);
        focusGrid();
    };

    /** Клик мимо поля: сохранить ввод, активную ячейку и фокус не трогать. */
    const onEditBlur = (): void => {
        const current = editingRef.current;
        if (current === null) {
            return;
        }
        setEditing(null);
        commitEdit(current);
    };

    const { openComment, cancelComment, commentHandlers } = useCellComment({ grid, pair, months, canEdit, navigation, canStart });

    // Уход со страницы: дописать открытый ввод в очередь, доотправить её и предупредить.
    useEffect(() => {
        const onBeforeUnload = (event: BeforeUnloadEvent): void => {
            const current = editingRef.current;
            if (current !== null) {
                setEditing(null);
                commitEditRef.current(current);
            }
            if (!hasPending()) {
                return;
            }
            flushNow(true);
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', onBeforeUnload);

        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [hasPending, flushNow]);

    const onGridKeyDown = (event: KeyboardEvent<HTMLDivElement>): void => {
        if (editing !== null || event.target !== event.currentTarget) {
            return;
        }
        const position = active ?? { row: 0, col: 0 };
        const arrows: Record<string, [number, number]> = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1] };
        const arrow = arrows[event.key];
        if (arrow !== undefined) {
            event.preventDefault();
            setActive(active === null ? position : move(position, arrow[0], arrow[1]));

            return;
        }
        if (event.key === 'Tab') {
            const next = move(position, 0, event.shiftKey ? -1 : 1);
            if (next.col !== position.col) {
                event.preventDefault();
                setActive(next);
            }

            return;
        }
        // Выделения нет (или его статья исчезла): Delete и ввод попали бы в первую строку. Enter только открывает поле.
        if (active === null && (event.shiftKey || (event.key !== 'Enter' && event.key !== 'F2'))) {
            return;
        }
        if (event.key === 'Enter' && event.shiftKey) {
            event.preventDefault();
            openComment(position);

            return;
        }
        if (event.key === 'Enter' || event.key === 'F2') {
            event.preventDefault();
            startEdit(position);

            return;
        }
        if (event.key === 'Delete' || event.key === 'Backspace') {
            event.preventDefault();
            if (canStart(position)) {
                commitText(position, '0');
            }

            return;
        }
        if (event.key.length === 1 && /[\d\-−,.]/.test(event.key) && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
            startEdit(position, event.key);
        }
    };

    const onEditKeyDown = (event: KeyboardEvent<HTMLInputElement>): void => {
        const current = editingRef.current;
        if (event.key === 'Enter' && event.shiftKey && current !== null) {
            event.preventDefault();
            const position = { row: editRow(current), col: current.position.col };
            finishEdit(0, 0);
            openComment(position);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            finishEdit(1, 0);
        } else if (event.key === 'Tab') {
            event.preventDefault();
            finishEdit(0, event.shiftKey ? -1 : 1);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            setEditing(null);
            focusGrid();
        }
    };

    const onCellMouseDown = (position: CellPosition): void => {
        const current = editingRef.current;
        if (current !== null && editRow(current) === position.row && current.position.col === position.col) {
            return;
        }
        setActive(position, false);
    };

    const onCellContextMenu = (position: CellPosition, event: MouseEvent): void => {
        if (!canStart(position)) {
            return;
        }
        event.preventDefault();
        openComment(position);
    };

    const lastInvalid = [...invalid.values()].at(-1);
    const inputError = lastInvalid === undefined ? null
        : `Не удалось разобрать «${lastInvalid.rawText}» (${lastInvalid.name}, ${MONTH_NAMES[Number(lastInvalid.month.slice(5, 7)) - 1]}). Введите число: 600000, 600 000 или 600000,50. Значение не сохранено.`;

    const clipboard = useGridClipboard({
        rows, months, active, pair, clearInvalid, setCells: grid.setCells,
        enabled: editing === null && canEdit && !grid.outdated,
    });

    const leaveSlice = (): void => {
        onEditBlur();
        // Пометки ошибок относятся к прежней паре: сам ввод остаётся в списке несохранённого.
        grid.addRejected([...invalidRef.current.values()].map((cell) => ({ ...cell, inputOnly: true })));
        setActive(null);
        cancelComment();
        setInvalid(new Map());
    };

    return {
        leaveSlice,
        handlers: {
            ...clipboard,
            editing: editing === null ? null : { ...editing, position: { row: editRow(editing), col: editing.position.col } },
            invalidKeys: new Set(invalid.keys()),
            inputError, inputRef, ...commentHandlers,
            onGridKeyDown, onCellMouseDown, onCellContextMenu, onEditBlur, onEditKeyDown,
            onCellDoubleClick(position) {
                // Двойной клик внутри открытого поля выделяет слово, а не начинает правку заново.
                const current = editingRef.current;
                if (current === null || editRow(current) !== position.row || current.position.col !== position.col) {
                    startEdit(position);
                }
            },
            onEditChange(text) {
                const current = editingRef.current;
                if (current !== null) {
                    setEditing({ ...current, text });
                }
            },

        },
    };
}
