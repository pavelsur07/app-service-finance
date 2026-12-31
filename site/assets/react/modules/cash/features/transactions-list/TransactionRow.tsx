import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import type { TreeNode } from '@/dds_tree_rows.js';
import { CategoryButton } from './AssignmentControls';
import { ROUTES } from './transactions.api';
import type { TransactionRow as Row } from './transactions.types';

import type { BalanceStatuses } from './useBalanceStatuses';

export interface TransactionRowProps {
    balance?: BalanceStatuses;
    row: Row;
    tree: TreeNode[];
    chooseCategory: (id: string) => void;
    /** Вся страница в рублях — «₽» в заголовке, не в строке. */
    allRub: boolean;
    selected: boolean;
    canWrite: boolean;
    /** Текущие фильтры (`?…`) — «Редактировать» возвращает к ним. */
    search: string;
    busy: boolean;
    onSelect: (selected: boolean) => void;
    onAccept: () => void;
    onDismiss: () => void;
    onAutoRule: () => void;
    onCreateFrom: () => void;
    onDelete: () => void;
}

const REFUND = { refund: 'Возврат', full: 'Возвращено полностью', partial: 'Частичный возврат' };
const DECISION = {
    pending: 'Нужно решение по ОПиУ',
    reverse: 'Сторно подтверждено',
    keep: 'Без сторно',
    exclude: 'Не влияет на ОПиУ',
    mixed: 'Разные решения ОПиУ',
};

const PNL = {
    violated: { icon: 'ti-alert-triangle text-warning', text: 'Документ создан без полного маппинга категорий ОПиУ' },
    done: { icon: null, text: 'Документы ОПиУ созданы на всю сумму' },
    available: { icon: 'ti-file-plus text-secondary', text: 'Можно создать документ ОПиУ' },
} as const;

/** Строка операции: дата/счёт, сумма DS-Money, статьи и подсказка ИИ, контрагент, ОПиУ, меню. */
export function TransactionRow({ balance, row, tree, chooseCategory, allRub, selected, canWrite, search, busy, ...on }: TransactionRowProps): JSX.Element {
    const posting = balance?.[row.transfer_id ?? row.id];
    const inflow = row.direction === 'INFLOW';
    const date = formatDateRu(row.occurred_at);
    const transferHref = row.transfer_id === null ? null : ROUTES.transfer(row.transfer_id);
    const pnl = row.pnl_status === 'unavailable' ? null : PNL[row.pnl_status];
    const suggestion = row.ai_suggestion;

    return (
        <tr className={selected ? 'table-active' : undefined}>
            {canWrite && <td>
                <input
                    type="checkbox"
                    className="form-check-input m-0"
                    checked={selected}
                    disabled={busy || transferHref !== null}
                    aria-label={`Выбрать транзакцию от ${date}`}
                    onChange={(e) => on.onSelect(e.target.checked)}
                />
            </td>}
            <td>
                <div className="vf-ops-date">{date}</div>
                <div className="vf-ops-sub vf-ops-clip" title={row.account.name}>{row.account.name}</div>
            </td>
            <td className="text-end vf-ops-amount">
                <Amount value={row.matched_amount ?? row.amount} income={inflow} signed negate={!inflow} currency={allRub ? null : currencySymbol(row.currency)} />
                {row.matched_amount !== null && <div className="vf-ops-sub">из <Amount value={row.amount} signed negate={!inflow} /></div>}
            </td>
            <td>
                {canWrite && transferHref === null && row.splits_count <= 1 && row.unallocated ? (
                    <CategoryButton row={row} tree={tree} busy={busy} onChoose={chooseCategory} />
                ) : row.unallocated ? (
                    <span className="vf-ops-badge-warn">Не распределено</span>
                ) : (
                    <div className="vf-ops-strong">
                        {row.categories.join(', ') || 'Перевод'}
                    </div>
                )}
                {row.refund && transferHref === null && (
                    <a href={ROUTES.refunds(row.id)} className="d-flex flex-wrap align-items-center gap-1 mt-1 small">
                        <span className="badge bg-azure-lt">{REFUND[row.refund.status]}</span>
                        <span>{DECISION[row.refund.decision]}</span>
                    </a>
                )}
                {row.ai_auto_applied_confidence !== null && (
                    <>
                        {' '}
                        <span className="badge bg-azure-lt vf-ops-ai-auto" title={`Статья проставлена ИИ автоматически, уверенность ${row.ai_auto_applied_confidence}%. Изменить — в операции.`}>
                            <i className="ti ti-bulb me-1" aria-hidden="true" />ИИ
                        </span>
                    </>
                )}
                {suggestion !== null && (
                    <div className="vf-ops-ai-suggestion d-flex flex-wrap align-items-center gap-1 mt-1">
                        <span className="badge bg-azure-lt" title={`Подсказка ИИ${suggestion.needs_review ? ', требует проверки' : ''}. Уверенность ${suggestion.confidence_percent}%`}>
                            <i className="ti ti-bulb me-1" aria-hidden="true" />ИИ: {suggestion.category_name} · {suggestion.confidence_percent}%
                        </span>
                        {canWrite && (
                            <>
                                <button type="button" className="btn btn-sm btn-ghost-success py-0 px-1" disabled={busy} title={`Проставить статью «${suggestion.category_name}»`} onClick={on.onAccept}>Принять</button>
                                <button type="button" className="btn btn-sm btn-ghost-secondary py-0 px-1" disabled={busy} title="Скрыть подсказку, статья не меняется" onClick={on.onDismiss}>Отклонить</button>
                            </>
                        )}
                    </div>
                )}
                <div className="vf-ops-sub">
                    {row.project !== null && `${row.project.name} · `}
                    {transferHref !== null ? (
                        <a href={transferHref}>Открыть перевод</a>
                    ) : canWrite && (
                        <a href={ROUTES.splits(row.id)} title="Разнести операцию по нескольким статьям">{row.splits_count > 1 ? 'изменить разбивку' : 'разбить'}</a>
                    )}
                </div>
            </td>
            <td>
                {row.counterparty !== null ? (
                    <div className="vf-ops-strong vf-ops-clip" title={row.counterparty.name}>{row.counterparty.name}</div>
                ) : (
                    <div className="text-secondary">—</div>
                )}
                {row.description && <div className="vf-ops-sub vf-ops-clip" title={row.description}>{row.description}</div>}
            </td>
            <td className="text-center text-nowrap">
                {canWrite && row.pnl_status === 'available' ? (
                    <button className="btn btn-ghost-secondary vf-ops-icon" type="button" title="Создать документ ОПиУ" aria-label="Создать документ ОПиУ" disabled={busy} onClick={on.onCreateFrom}><i className="ti ti-file-plus" /></button>
                ) : canWrite && pnl === null ? (
                    <DropdownMenu label="—" buttonClassName="btn btn-ghost-secondary vf-ops-icon" ariaLabel="Почему ОПиУ недоступна" panelClassName="vf-ops-why">
                        {() => <span>{row.pnl_reason}</span>}
                    </DropdownMenu>
                ) : pnl !== null && row.pnl_status === 'done' ? (
                    <span role="img" aria-label={pnl.text} title={pnl.text}>
                        <svg className="vf-ops-pnl-done" viewBox="0 0 24 24" aria-hidden="true">
                            <path className="vf-ops-pnl-done__sheet" d="M14 2H7a3 3 0 0 0-3 3v14a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3V8z" />
                            <path className="vf-ops-pnl-done__check" d="M8.2 14.2l2.8 2.8 5-5.6" />
                        </svg>
                    </span>
                ) : pnl !== null ? (
                    <i className={`ti ${pnl.icon}`} role="img" aria-label={pnl.text} title={pnl.text} />
                ) : (
                    <span className="text-secondary" title="ОПиУ недоступна">—</span>
                )}
            </td>
            {balance && <td className="text-nowrap">
                {posting ? <a href={posting.url} title={posting.detail ?? posting.label}
                    className={posting.status === 'error' ? 'text-danger' : posting.status === 'setup' ? 'text-warning' : posting.status === 'posted' ? 'text-success' : 'text-secondary'}>
                    {posting.label}
                </a> : '—'}
            </td>}
            <td className="text-end">
                {canWrite && transferHref === null && (
                    <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn btn-ghost-secondary btn-icon vf-ops-icon" ariaLabel="Действия с операцией">
                        {(close) => (
                            <>
                                <a className="dropdown-item" role="menuitem" href={`${ROUTES.edit(row.id)}${search}`}>
                                    <i className="ti ti-pencil me-2" aria-hidden="true" /> Редактировать
                                </a>
                                <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); on.onAutoRule(); }}>
                                    <i className="ti ti-settings-automation me-2" aria-hidden="true" /> Автоправило
                                </button>
                                <a className="dropdown-item" role="menuitem" href={ROUTES.newRuleFrom(row.id)}>
                                    <i className="ti ti-wand me-2" aria-hidden="true" /> Создать правило из операции
                                </a>
                                {row.create_from !== null && (
                                    <button
                                        type="button"
                                        className="dropdown-item d-flex align-items-center gap-2"
                                        role="menuitem"
                                        disabled={!row.create_from.allowed || busy}
                                        title={row.create_from.reason ?? undefined}
                                        onClick={() => { close(); on.onCreateFrom(); }}
                                    >
                                        <i className="ti ti-copy" aria-hidden="true" /> Создать на основании
                                    </button>
                                )}
                                <a className="dropdown-item" role="menuitem" href={ROUTES.refunds(row.id)}>
                                    <i className="ti ti-arrow-back-up me-2" aria-hidden="true" /> Возвраты
                                </a>
                                <div className="dropdown-divider" />
                                <button type="button" className="dropdown-item text-danger" role="menuitem" onClick={() => { close(); on.onDelete(); }}>
                                    <i className="ti ti-trash me-2" aria-hidden="true" /> Удалить
                                </button>
                            </>
                        )}
                    </DropdownMenu>
                )}
            </td>
        </tr>
    );
}
