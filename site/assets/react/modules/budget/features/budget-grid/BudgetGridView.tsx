import type { ClipboardEvent, KeyboardEvent, MouseEvent, ReactNode, Ref, RefObject } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { ReportArticle, ReportTable } from '@/react/shared/report/ReportTable';
import { resultClass } from '@/react/shared/report/results';
import { formatPercent, formatValue } from './amount';
import type { BudgetGridRow, CellPosition } from './budget-grid.types';
import type { VisibleRow } from './grid-logic';
import styles from './BudgetGrid.module.css';

const MONTH_LABELS = ['Янв', 'Фев', 'Мар', 'Апр', 'Май', 'Июн', 'Июл', 'Авг', 'Сен', 'Окт', 'Ноя', 'Дек'];

export interface CommentDraft {
    title: string;
    text: string;
}

export interface BudgetGridViewProps {
    months: string[];
    rows: VisibleRow[];
    canEdit: boolean;
    readOnlyHint: string | null;
    active: CellPosition | null;
    editing: { position: CellPosition; text: string } | null;
    invalidKeys: Set<string>;
    unsavedKeys: Set<string>;
    inputError: string | null;
    pasteMessage: string | null;
    warnings: string[];
    lockedMessage: string | null;
    unsavedLabels: string[];
    comment: CommentDraft | null;
    /** Почему открытый комментарий не сохранить; `null` — можно. */
    commentBlocked: string | null;
    /** Правки, которые сервер не принял: «статья · месяц: значение». */
    rejected: { key: string; label: string }[];
    /** Среди них есть правки к недоступным статьям, а не только нечисловой ввод. */
    rejectedBlocked: boolean;
    onRejectedClose: () => void;
    /** Сообщения страницы над сеткой. */
    notice: ReactNode;
    /** Панель загрузки из Excel или правила. */
    fillPanel: ReactNode;
    loading: boolean;
    loadError: string | null;
    /** Суммы прежние, пока сетка не обновится. */
    outdated: boolean;
    onReload: () => void;
    scrollerRef: Ref<HTMLDivElement>;
    inputRef: RefObject<HTMLInputElement>;
    onToggle: (rowId: string) => void;
    onCellMouseDown: (position: CellPosition) => void;
    onCellDoubleClick: (position: CellPosition) => void;
    onCellContextMenu: (position: CellPosition, event: MouseEvent) => void;
    onGridKeyDown: (event: KeyboardEvent<HTMLDivElement>) => void;
    onPaste: (event: ClipboardEvent<HTMLDivElement>) => void;
    onEditChange: (text: string) => void;
    onEditKeyDown: (event: KeyboardEvent<HTMLInputElement>) => void;
    onEditBlur: () => void;
    onCommentChange: (text: string) => void;
    onCommentSave: () => void;
    onCommentCancel: () => void;
}

interface ValueProps {
    value: string;
    row: BudgetGridRow;
    /** Пустая ячейка вместо нуля (лист без плана). */
    blankZero: boolean;
    /** Закрыта полем ввода — не читать экранному диктору. */
    hidden?: boolean;
}

function Value({ value, row, blankZero, hidden }: ValueProps): JSX.Element | null {
    const formatted = formatValue(value, row.format);
    if (formatted.zero && blankZero) {
        return null;
    }

    return (
        <span className={cn('vf-amount', formatted.zero && 'vf-amount--zero')} aria-hidden={hidden || undefined}>
            {formatted.whole}
            {formatted.minor !== null && <span className="vf-amount__minor">{formatted.minor}</span>}
        </span>
    );
}

const HOTKEYS = 'Клик или Enter — ввод · Enter/Tab — сохранить и дальше · Стрелки · Esc — отмена · Delete — очистить · Shift+Enter — комментарий · Ctrl+V — вставка из Excel';
const SKELETON_ROWS = 8;

/** Подсказка ячейки: полная сумма (узкая колонка может её сократить), правило, комментарий. */
function cellTitle(row: BudgetGridRow, value: string, comment: string | undefined): string | undefined {
    const formatted = formatValue(value, row.format);
    const parts = formatted.zero ? [] : [`${formatted.whole}${formatted.minor ?? ''}`];
    if (row.rule !== null) {
        parts.push(`Считается по правилу: ${formatPercent(row.rule.percent)} от «${row.rule.baseName}»`);
    }
    if (comment !== undefined) {
        parts.push(comment);
    }

    return parts.length === 0 ? undefined : parts.join('\n');
}

function monthHeaders(months: string[]): JSX.Element {
    return (
        <>
            {months.map((month, index) => <th key={month} scope="col" className="text-end">{MONTH_LABELS[index]}</th>)}
            <th scope="col" className="text-end budget-total">Итого</th>
        </>
    );
}

const SKELETON_MONTHS = MONTH_LABELS.map((_, index) => String(index));

function Skeleton(): JSX.Element {
    return (
        <div aria-busy="true" aria-label="Загружаю план" data-budget-skeleton>
            <ReportTable label="Загружаю план" article="Статья, ₽" className="budget-table" columnCount={13} headers={monthHeaders(SKELETON_MONTHS)}>
                {Array.from({ length: SKELETON_ROWS }, (_, index) => (
                    <tr key={index}>
                        {Array.from({ length: 14 }, (_cell, col) => <td key={col}><span className={styles.skeletonBar} /></td>)}
                    </tr>
                ))}
            </ReportTable>
        </div>
    );
}

/** Сетка «статьи × 12 месяцев» (BUDGET-SPEC §5, refs 10, 11, 16–18). Только разметка: ввод и выбор ячейки — в useCellEditing и useGridNavigation. */
export function BudgetGridView(props: BudgetGridViewProps): JSX.Element {
    const { months, rows, active, editing } = props;
    const canEdit = props.canEdit && !props.outdated;
    const showSkeleton = props.loading && rows.length === 0 && props.loadError === null;

    return (
        <div className="budget-sheet">
            {props.notice}

            {props.fillPanel}

            {props.lockedMessage !== null && (
                <div className="alert alert-danger mb-2" role="alert" data-budget-locked>
                    <div>
                        <strong>{props.lockedMessage}</strong>{' '}
                        Экран переключён в режим чтения, изменения не сохранены.
                    </div>
                    {props.unsavedLabels.length > 0 && (
                        <div className="mt-1">Несохранённые ячейки: {props.unsavedLabels.join('; ')}.</div>
                    )}
                    <button type="button" className="btn btn-sm mt-2" onClick={() => window.location.reload()}>Обновить страницу</button>
                </div>
            )}

            {props.rejected.length > 0 && (
                <div className="alert alert-warning alert-dismissible mb-2" role="alert" data-budget-rejected>
                    <div>
                        <strong>Эти правки не сохранены.</strong>
                        {props.lockedMessage === null && props.rejectedBlocked && ' Статьи теперь считаются по правилу «% от строки» или недоступны для ввода.'}
                        <ul className="mb-0 mt-1 overflow-auto" style={{ maxHeight: '12rem' }}>
                            {props.rejected.map(({ key, label }) => <li key={key}>{label}</li>)}
                        </ul>
                    </div>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onRejectedClose} />
                </div>
            )}

            {props.readOnlyHint !== null && props.lockedMessage === null && (
                <div className="text-secondary mb-2">{props.readOnlyHint}</div>
            )}

            {props.loadError !== null && (
                <div className="alert alert-danger mb-2 d-flex flex-wrap align-items-center gap-3" role="alert" data-budget-load-error>
                    <div>
                        <strong>{props.outdated ? 'Не удалось обновить план.' : 'Не удалось загрузить план.'}</strong> {props.loadError}
                        {props.outdated && ` Показаны прежние суммы${props.canEdit ? ', правка недоступна до обновления' : ''}.`}
                    </div>
                    <button type="button" className="btn btn-sm" onClick={props.onReload}>Повторить</button>
                </div>
            )}
            {props.outdated && props.loadError === null && (
                <div className="text-secondary mb-2" role="status">Обновляю план…</div>
            )}
            {props.comment !== null && (
                <div className={styles.commentPopover} role="dialog" aria-label={`Комментарий: ${props.comment.title}`} data-budget-comment>
                    <label className="form-label" htmlFor="budget-comment">Комментарий: {props.comment.title}</label>
                    <textarea
                        id="budget-comment"
                        className="form-control"
                        rows={3}
                        maxLength={500}
                        autoFocus
                        value={props.comment.text}
                        aria-describedby={props.commentBlocked === null ? undefined : 'budget-comment-blocked'}
                        onChange={(event) => props.onCommentChange(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Escape') {
                                event.preventDefault();
                                props.onCommentCancel();
                            } else if (event.key === 'Enter' && !event.shiftKey) {
                                event.preventDefault();
                                props.onCommentSave();
                            }
                        }}
                    />
                    <div className={styles.commentHint}>
                        <span>Enter — сохранить, Shift+Enter — новая строка, Esc — закрыть</span>
                        <span>{props.comment.text.length}/500</span>
                    </div>
                    {props.commentBlocked !== null && <div id="budget-comment-blocked" className="text-danger small mt-2" role="alert">{props.commentBlocked}</div>}
                    <div className="d-flex justify-content-end gap-2 mt-2">
                        <button type="button" className="btn btn-sm" onClick={props.onCommentCancel}>Отмена</button>
                        <button type="button" className="btn btn-sm btn-primary" disabled={props.outdated || props.commentBlocked !== null} onClick={props.onCommentSave}>Сохранить</button>
                    </div>
                </div>
            )}

            <div
                ref={props.scrollerRef}
                data-report-scroll
                className={cn(styles.scroller, props.outdated && 'opacity-50')}
                aria-busy={props.outdated && props.loading}
                tabIndex={0}
                role={rows.length > 0 ? 'grid' : undefined}
                aria-label="План по статьям ОПиУ и месяцам"
                aria-rowcount={rows.length > 0 ? rows.length + 1 : undefined}
                onKeyDown={props.onGridKeyDown}
                onPaste={props.onPaste}
            >
                {showSkeleton && <Skeleton />}
                {rows.length > 0 && (
                    <ReportTable label="План по статьям ОПиУ и месяцам" article="Статья, ₽" className={cn('budget-table', styles.grid)}
                        columnCount={months.length + 1} headers={monthHeaders(months)}>
                        {rows.map(({ row, hasChildren, collapsed }, rowIndex) => (
                            <tr
                                key={row.id}
                                className={cn((hasChildren || row.type === 'SUBTOTAL') && 'fw-bold', row.type === 'KPI' && 'budget-kpi', resultClass(row))}
                            >
                                <ReportArticle
                                    name={row.name}
                                    level={row.level}
                                    expanded={!collapsed}
                                    onToggle={hasChildren ? () => props.onToggle(row.id) : undefined}
                                    note={row.rule === null ? undefined : <span data-budget-rule>{formatPercent(row.rule.percent)} от {row.rule.baseName}</span>}
                                />
                            {months.map((month, colIndex) => {
                                const key = `${row.id}|${month}`;
                                const isActive = active?.row === rowIndex && active.col === colIndex;
                                const isEditing = editing?.position.row === rowIndex && editing.position.col === colIndex;
                                const comment = row.comments[month];
                                const editableCell = row.editable && canEdit;
                                const unsaved = props.unsavedKeys.has(key);

                                return (
                                    <td
                                        key={month}
                                        role="gridcell"
                                        aria-selected={isActive}
                                        aria-invalid={props.invalidKeys.has(key) || undefined}
                                        title={cellTitle(row, row.values[month] ?? '0', comment)}
                                        className={cn(
                                            styles.cell,
                                            editableCell ? styles.editable : row.editable && styles.readonlyCell,
                                            isActive && styles.active,
                                            props.invalidKeys.has(key) && styles.invalid,
                                        )}
                                        onMouseDown={() => props.onCellMouseDown({ row: rowIndex, col: colIndex })}
                                        onDoubleClick={() => props.onCellDoubleClick({ row: rowIndex, col: colIndex })}
                                        onContextMenu={(event) => props.onCellContextMenu({ row: rowIndex, col: colIndex }, event)}
                                    >
                                        {unsaved && <span className={styles.unsavedDot} title="Не сохранено" data-budget-unsaved />}
                                        {comment !== undefined && <span className={styles.commentMark} aria-hidden="true" data-budget-comment-mark />}
                                        {isEditing && editing !== null ? (
                                            <input
                                                ref={props.inputRef}
                                                className={styles.input}
                                                inputMode="decimal"
                                                size={1}
                                                aria-label={`${row.name}, ${MONTH_LABELS[colIndex]}`}
                                                value={editing.text}
                                                onChange={(event) => props.onEditChange(event.target.value)}
                                                onKeyDown={props.onEditKeyDown}
                                                onBlur={props.onEditBlur}
                                            />
                                        ) : null}
                                        {/* Под полем ввода сумма остаётся: по ней держится ширина столбца. */}
                                        <Value value={row.values[month] ?? '0'} row={row} blankZero={row.editable || row.rule !== null} hidden={isEditing} />
                                    </td>
                                );
                            })}
                                <td className={cn(styles.cell, 'budget-total fw-bold')} title={cellTitle(row, row.total, undefined)}>
                                    <Value value={row.total} row={row} blankZero={false} />
                                </td>
                            </tr>
                        ))}
                    </ReportTable>
                )}
            </div>

            {rows.length > 0 && (
                <div className={styles.footer}>
                    {props.inputError !== null && <div className="text-danger" role="alert" data-budget-input-error>{props.inputError}</div>}
                    {props.pasteMessage !== null && <div role="status" data-budget-paste-message>{props.pasteMessage}</div>}
                    {props.warnings.map((warning) => <div key={warning} className="text-warning">{warning}</div>)}
                    {canEdit && <div className={cn(styles.hotkeys, 'budget-hotkeys')}>{HOTKEYS}</div>}
                </div>
            )}
        </div>
    );
}
