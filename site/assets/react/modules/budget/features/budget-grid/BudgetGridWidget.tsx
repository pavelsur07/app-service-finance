import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ClipboardEvent, KeyboardEvent, MouseEvent } from 'react';
import { ReportToolbar } from '@/react/shared/report/ReportToolbar';
import { inputToStored, isZero, parseAmountInput, storedToInput } from './amount';
import type { BudgetFillHelper, BudgetGridRow, CellPosition, PendingCell, RejectedCell, SelectedPair } from './budget-grid.types';
import { BudgetFillDialog } from './BudgetFillDialog';
import { BudgetImportPanel } from './BudgetImportPanel';
import { BudgetRulePanel } from './BudgetRulePanel';
import { BudgetGridView } from './BudgetGridView';
import type { CommentDraft } from './BudgetGridView';
import { plural } from './fill-logic';
import { lostInput, pendingKey, planPaste, visibleRows } from './grid-logic';
import { BudgetSlicePills } from './BudgetSlicePills';
import { HelpersMenu, SaveIndicator } from './BudgetHeadControls';
import { BudgetVersionHeader } from './BudgetVersionHeader';
import type { VersionPageProps } from '../../shared/budget-page.types';
import type { BudgetSlice } from './slice';
import { initialSlice, sliceKey, sliceParams, sliceScope, sliceSumLabel, sliceToPair } from './slice';
import { useBudgetGrid } from './useBudgetGrid';

const COLLAPSED_STORAGE_KEY = 'vf.budget.collapsed';
const MONTH_NAMES = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

function readCollapsed(): Set<string> {
    try {
        const raw = window.localStorage.getItem(COLLAPSED_STORAGE_KEY);
        const parsed: unknown = raw === null ? [] : JSON.parse(raw);

        return new Set(Array.isArray(parsed) ? parsed.filter((id): id is string => typeof id === 'string') : []);
    } catch {
        return new Set();
    }
}

function writeCollapsed(ids: Set<string>): void {
    try {
        window.localStorage.setItem(COLLAPSED_STORAGE_KEY, JSON.stringify([...ids]));
    } catch {
        // Свёртка — удобство: без хранилища просто не запоминается.
    }
}

interface EditState {
    /** Строка — на момент открытия: после обновления сетки статья может сдвинуться, место ищется по `row.id`. */
    position: CellPosition;
    row: BudgetGridRow;
    text: string;
    /** Текст поля без правки: по нему видно, вводил ли пользователь что-то. */
    initial: string;
    selectAll: boolean;
}

interface PendingTarget extends SelectedPair {
    rowId: string;
    month: string;
}

const pairValueOf = (pair: SelectedPair | null): string =>
    pair === null ? 'all' : `${pair.projectDirectionId}|${pair.responsibilityCenterId}`;

/**
 * Smart-часть сетки бюджета: выбор ячейки, клавиатура, вставка из Excel, комментарий, свёртка
 * групп, разрез «проект / ЦФО» в адресе; индикатор сохранения и «Помощники ▾» в шапке страницы.
 */
export function BudgetGridWidget(props: VersionPageProps): JSX.Element {
    const [versionName, setVersionName] = useState(props.version.name);
    const [slice, setSlice] = useState<BudgetSlice>(() => initialSlice(props.pairs, window.location.search));
    const pair = useMemo(() => sliceToPair(slice), [slice]);
    const grid = useBudgetGrid(props, slice);
    const { hasPending, flushNow } = grid;
    const [collapsed, setCollapsed] = useState<Set<string>>(readCollapsed);
    /** Выделение держится за статью, а не за номер строки: при обновлении сетки строки сдвигаются. */
    const [activeCell, setActiveCell] = useState<{ rowId: string; col: number; scroll: boolean } | null>(null);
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
    const [pasteMessage, setPasteMessage] = useState<string | null>(null);
    /** Черновик комментария привязан к статье, месяцу и паре, а не к номеру видимой строки. */
    const [comment, setComment] = useState<(CommentDraft & PendingTarget) | null>(null);
    /** Область прокрутки — состояние: панель отчёта измеряет её после появления. */
    const [viewport, setViewport] = useState<HTMLDivElement | null>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    const [fillOpen, setFillOpen] = useState(false);
    const [fillHelper, setFillHelper] = useState<BudgetFillHelper>('last_year_fact');
    const [fillMessage, setFillMessage] = useState<string | null>(null);
    const [importOpen, setImportOpen] = useState(false);
    const [rulesOpen, setRulesOpen] = useState(false);

    const months = grid.data?.months ?? [];
    /** Сетку перечитывают после каждой записи; панель отчёта измеряет таблицу заново, только когда сменились месяцы. */
    const monthsKey = months.join();
    const columns = useMemo(() => monthsKey.split(','), [monthsKey]);
    const rows = useMemo(() => visibleRows(grid.data?.rows ?? [], collapsed), [grid.data, collapsed]);

    const canEdit = props.editable && props.canWrite && pair !== null && grid.lockedMessage === null;
    // Не черновик и роль «Чтение» — баннеры страницы; здесь только режим суммы.
    let readOnlyHint: string | null = null;
    if (props.editable && props.canWrite && pair === null) {
        readOnlyHint = `Выберите проект и ЦФО, чтобы вводить план. Сейчас показана сумма ${sliceSumLabel(props.pairs, slice)} — только просмотр.`;
    }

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

    const pendingFor = (row: BudgetGridRow, month: string, amount: string, commentText: string | null): PendingCell | null => {
        if (pair === null) {
            return null;
        }

        return { rowId: row.id, month, amount, comment: commentText, projectDirectionId: pair.projectDirectionId, responsibilityCenterId: pair.responsibilityCenterId };
    };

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
        const cell = pendingFor(row, month, stored, row.comments[month] ?? null);
        if (cell !== null) {
            grid.setCells([cell]);
        }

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

    const openComment = (position: CellPosition): void => {
        const row = rowAt(position);
        const month = months[position.col];
        if (row === undefined || month === undefined || !canStart(position)) {
            return;
        }
        if (pair === null) {
            return;
        }
        setActive(position);
        setComment({ ...pair, rowId: row.id, month, title: `${row.name}, ${MONTH_NAMES[position.col]}`, text: row.comments[month] ?? '' });
    };

    // Статья могла стать недоступной, пока комментарий открыт: сервер отклонил бы всю очередь правок.
    let commentBlocked: string | null = null;
    if (comment !== null) {
        const row = grid.data?.rows.find((candidate) => candidate.id === comment.rowId);
        if (canEdit && row !== undefined && row.rule !== null) {
            commentBlocked = 'Статья теперь считается по правилу «% от строки». Чтобы сохранить комментарий, снимите правило.';
        } else if (!canEdit || row === undefined || !row.editable) {
            commentBlocked = 'Статью больше нельзя править, комментарий не сохранится.';
        }
    }

    const saveComment = (): void => {
        // Вместе с комментарием уходит сумма ячейки: прежняя затёрла бы записанную сервером.
        if (comment === null || grid.outdated || commentBlocked !== null) {
            return;
        }
        const row = grid.data?.rows.find((candidate) => candidate.id === comment.rowId);
        const samePair = pair !== null && pair.projectDirectionId === comment.projectDirectionId && pair.responsibilityCenterId === comment.responsibilityCenterId;
        if (row !== undefined && samePair) {
            const text = comment.text.trim();
            grid.setCells([{
                rowId: row.id,
                month: comment.month,
                amount: row.values[comment.month] ?? '0.00',
                comment: text === '' ? null : text,
                commentOnly: true,
                ...(text === '' && row.comments[comment.month] !== undefined ? { commentDeleted: true } : {}),
                projectDirectionId: comment.projectDirectionId,
                responsibilityCenterId: comment.responsibilityCenterId,
            }]);
        }
        setComment(null);
        focusGrid();
    };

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

    const onPaste = (event: ClipboardEvent<HTMLDivElement>): void => {
        if (editing !== null || active === null || !canEdit || grid.outdated) {
            return;
        }
        const text = event.clipboardData.getData('text/plain');
        if (text === '') {
            return;
        }
        event.preventDefault();
        const plan = planPaste(text, active, rows.map((visible) => visible.row), months, cellEditable);
        const cells = plan.cells
            .map((cell) => pendingFor(cell.row, cell.month, cell.amount, cell.row.comments[cell.month] ?? null))
            .filter((cell): cell is PendingCell => cell !== null);
        const skipped = plan.skipped;
        // Вставленное значение заменяет ошибочный ввод — пометка ошибки снимается.
        for (const cell of plan.cells) {
            clearInvalid(`${cell.row.id}|${cell.month}`);
        }
        grid.setCells(cells);
        setPasteMessage(`Вставлено ${cells.length} ${plural(cells.length, 'ячейка', 'ячейки', 'ячеек')}, пропущено ${skipped}.`);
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

    const collapse = (next: Set<string>): void => {
        setCollapsed(next);
        writeCollapsed(next);
        setActive(null);
        onEditBlur();
    };

    const onToggle = (rowId: string): void => {
        const next = new Set(collapsed);
        if (!next.delete(rowId)) {
            next.add(rowId);
        }
        collapse(next);
    };

    const groups = visibleRows(grid.data?.rows ?? [], new Set()).filter((row) => row.hasChildren).map(({ row }) => row.id);
    const allExpanded = !groups.some((id) => collapsed.has(id));

    const onSliceChange = (next: BudgetSlice): void => {
        onEditBlur();
        // Пометки ошибок относятся к прежней паре: сам ввод остаётся в списке несохранённого.
        grid.addRejected([...invalidRef.current.values()].map((cell) => ({ ...cell, inputOnly: true })));
        setSlice(next);
        setActive(null);
        setComment(null);
        setInvalid(new Map());
        const url = new URL(window.location.href);
        url.searchParams.delete('all');
        for (const [key, value] of Object.entries(sliceParams(next))) {
            url.searchParams.set(key, value);
        }
        window.history.replaceState(null, '', url.toString());
    };

    const exportUrl = pair === null
        ? props.exportUrl
        : `${props.exportUrl}?${new URLSearchParams({ project: pair.projectDirectionId, center: pair.responsibilityCenterId }).toString()}`;

    const unsavedForPair = new Set(
        grid.unsaved.filter((cell) => pair !== null && cell.projectDirectionId === pair.projectDirectionId && cell.responsibilityCenterId === pair.responsibilityCenterId)
            .map((cell) => `${cell.rowId}|${cell.month}`),
    );
    const names = new Map((grid.data?.rows ?? []).map((row) => [row.id, row.name]));
    const unsavedLabels = grid.unsaved.map((cell) => {
        const monthIndex = Number(cell.month.slice(5, 7)) - 1;

        return `${names.get(cell.rowId) ?? 'статья'} · ${MONTH_NAMES[monthIndex] ?? cell.month}`;
    });
    const rejected = grid.rejected.map((cell) => {
        const pairLabel = props.pairs.length > 1 ? props.pairs.find((item) => pairValueOf(item) === pairValueOf(cell))?.label : undefined;
        const month = MONTH_NAMES[Number(cell.month.slice(5, 7)) - 1] ?? cell.month;
        // Как ввели, с копейками: по этому списку правку повторяют.
        const amount = cell.rawText === undefined ? storedToInput(cell.amount, cell.flow) || '0' : `«${cell.rawText}» — не число`;
        const parts = [
            ...(cell.amountSaved === true ? [] : [amount]),
            ...(cell.comment === null ? [] : [`комментарий «${cell.comment}»`]),
            ...(cell.commentDeleted === true ? ['удаление комментария'] : []),
        ];

        const label = `${cell.name} · ${month}${pairLabel === undefined ? '' : ` · ${pairLabel}`}: ${parts.join(', ')}`;

        return { key: pendingKey(cell), label };
    });
    const lastInvalid = [...invalid.values()].at(-1);
    const inputError = lastInvalid === undefined ? null
        : `Не удалось разобрать «${lastInvalid.rawText}» (${lastInvalid.name}, ${MONTH_NAMES[Number(lastInvalid.month.slice(5, 7)) - 1]}). Введите число: 600000, 600 000 или 600000,50. Значение не сохранено.`;
    const noLeaves = grid.data !== null && !grid.data.rows.some((row) => row.editable);

    // Помощники — только в черновике, с правом записи и выбранной парой (ui-ux.md, экран 4).
    let fillDisabledReason: string | null = null;
    if (!props.editable) {
        fillDisabledReason = 'Вариант не черновик — помощники, загрузка и правила недоступны.';
    } else if (!props.canWrite) {
        fillDisabledReason = 'Нужно право записи в финансах.';
    } else if (pair === null) {
        fillDisabledReason = 'Выберите проект и ЦФО.';
    } else if (grid.lockedMessage !== null || grid.data === null) {
        fillDisabledReason = 'Сетка недоступна для правки.';
    }
    const openPanel = (panel: 'fill' | 'import' | 'rules'): void => {
        setFillOpen(panel === 'fill');
        setImportOpen(panel === 'import');
        setRulesOpen(panel === 'rules');
        setFillMessage(null);
    };
    const panelKey = pair === null ? 'all' : sliceKey(slice);
    const importPanel = importOpen && fillDisabledReason === null && pair !== null && grid.data !== null ? (
        <BudgetImportPanel
            key={panelKey}
            importUrl={props.importUrl}
            csrfToken={props.csrfToken}
            pair={pair}
            pairLabel={props.pairs.find((item) => pairValueOf(item) === pairValueOf(pair))?.label ?? ''}
            rows={grid.data.rows}
            busy={grid.saveState === 'saving' || grid.hasPending()}
            onApplied={(changed) => {
                setImportOpen(false);
                setFillMessage(`Загружено ${changed} ${plural(changed, 'ячейка', 'ячейки', 'ячеек')}.`);
            }}
            write={grid.serverWrite}
            onClose={() => setImportOpen(false)}
        />
    ) : null;
    const rulesPanel = rulesOpen && fillDisabledReason === null && pair !== null && grid.data !== null ? (
        <BudgetRulePanel
            key={panelKey}
            rulesUrl={props.rulesUrl}
            rulesDeleteUrl={props.rulesDeleteUrl}
            csrfToken={props.csrfToken}
            pair={pair}
            rows={grid.data.rows}
            busy={grid.saveState === 'saving' || grid.hasPending()}
            outdated={grid.outdated}
            onChanged={setFillMessage}
            write={grid.serverWrite}
            onClose={() => setRulesOpen(false)}
        />
    ) : null;
    const fillPanel = rulesPanel ?? importPanel;
    const selectedPair = pair === null ? undefined : props.pairs.find((item) => pairValueOf(item) === pairValueOf(pair));
    const fillDialog = fillOpen && fillDisabledReason === null && pair !== null && grid.data !== null ? (
        <BudgetFillDialog
            key={`${panelKey}|${fillHelper}`}
            initialHelper={fillHelper}
            activeMonth={active === null ? undefined : months[active.col]}
            retrySave={grid.saveState === 'failed' ? grid.retry : undefined}
            fillUrl={props.fillUrl}
            csrfToken={props.csrfToken}
            pair={pair}
            sliceLabel={selectedPair === undefined ? '' : `${selectedPair.projectName} × ${selectedPair.centerName}`}
            versionName={versionName}
            year={props.year}
            months={grid.data.months}
            rows={grid.data.rows}
            busy={grid.saveState === 'saving' || grid.hasPending()}
            onApplied={(changed) => {
                setFillOpen(false);
                setFillMessage(changed === 0 ? 'План остался без изменений.' : `Заполнено ${changed} ${plural(changed, 'ячейка', 'ячейки', 'ячеек')}.`);
            }}
            write={grid.serverWrite}
            onClose={() => setFillOpen(false)}
        />
    ) : null;

    return (
        <>
            <BudgetVersionHeader
                data={props}
                name={versionName}
                onRename={setVersionName}
                pending={grid.hasPending() || grid.saveState === 'saving' || grid.saveState === 'failed'}
                locked={grid.lockedMessage !== null}
                exportUrl={exportUrl}
                saveIndicator={<SaveIndicator state={grid.saveState} error={grid.saveError} locked={grid.lockedMessage !== null} onRetry={grid.retry} />}
                helpers={<HelpersMenu
                    disabledReason={fillDisabledReason}
                    onHelper={(helper) => { setFillHelper(helper); openPanel('fill'); }}
                    onRule={() => openPanel('rules')}
                    onImport={() => openPanel('import')}
                />}
            />
            {props.pairs.length > 1 && <div className="d-none d-print-block mb-2">{sliceScope(props.pairs, slice)}</div>}
            {viewport !== null && (
                <ReportToolbar
                    viewport={viewport}
                    title="Разрез бюджета"
                    filtered={slice.project !== null || slice.center !== null}
                    canExpand={groups.length > 0}
                    allExpanded={allExpanded}
                    toggleAll={() => collapse(new Set(allExpanded ? groups : []))}
                    columns={columns}
                    moreLabel="Ещё месяцы справа"
                >
                    {props.pairs.length > 1 ? <BudgetSlicePills pairs={props.pairs} slice={slice} onChange={onSliceChange} /> : null}
                </ReportToolbar>
            )}
            {fillDialog}
            <BudgetGridView
                months={months}
                rows={rows}
                canEdit={canEdit}
                outdated={grid.outdated}
                readOnlyHint={readOnlyHint}
                active={active}
                editing={editing === null ? null : { ...editing, position: { row: editRow(editing), col: editing.position.col } }}
                invalidKeys={new Set(invalid.keys())}
                unsavedKeys={unsavedForPair}
                inputError={inputError}
                pasteMessage={pasteMessage}
                warnings={grid.data?.warnings ?? []}
                lockedMessage={grid.lockedMessage}
                unsavedLabels={unsavedLabels}
                comment={comment}
                commentBlocked={commentBlocked}
                rejected={rejected}
                rejectedBlocked={grid.rejected.some((cell) => cell.inputOnly !== true)}
                onRejectedClose={grid.clearRejected}
                notice={(
                    <>
                        {noLeaves && (
                            <div className="alert alert-info mb-2">
                                Сначала настройте статьи ОПиУ: в дереве нет статей для ввода.{' '}
                                <a href={props.plCategoriesUrl}>Справочник статей</a>
                            </div>
                        )}
                        {fillMessage !== null && <div className="text-secondary mb-2" role="status" data-budget-fill-message>{fillMessage}</div>}
                    </>
                )}
                fillPanel={fillPanel}
                loading={grid.loading}
                loadError={grid.loadError}
                onReload={grid.reload}
                scrollerRef={setViewport}
                inputRef={inputRef}
                onToggle={onToggle}
                onCellMouseDown={onCellMouseDown}
                onCellDoubleClick={(position) => {
                    // Двойной клик внутри открытого поля выделяет слово, а не начинает правку заново.
                    const current = editingRef.current;
                    if (current === null || editRow(current) !== position.row || current.position.col !== position.col) {
                        startEdit(position);
                    }
                }}
                onCellContextMenu={onCellContextMenu}
                onGridKeyDown={onGridKeyDown}
                onPaste={onPaste}
                onEditChange={(text) => {
                    const current = editingRef.current;
                    if (current !== null) {
                        setEditing({ ...current, text });
                    }
                }}
                onEditKeyDown={onEditKeyDown}
                onEditBlur={onEditBlur}
                onCommentChange={(text) => setComment((current) => (current === null ? null : { ...current, text }))}
                onCommentSave={saveComment}
                onCommentCancel={() => {
                    setComment(null);
                    focusGrid();
                }}
            />
        </>
    );
}
