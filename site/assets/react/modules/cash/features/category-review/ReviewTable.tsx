import { Fragment } from 'react';
import type { TreeNode } from '@/dds_tree_rows.js';
import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { ROUTES } from '../transactions-list/transactions.api';
import { Decision, Reasons } from './Decision';
import { aiOpinion, sectionsOf } from './review';
import type { Review, ReviewRow } from './review.api';

export interface RowActions {
    tree: readonly TreeNode[];
    canWrite: boolean;
    busy: ReadonlySet<string>;
    errors: Readonly<Record<string, string>>;
    onDecide: (row: ReviewRow, categoryId: string | null) => void;
    onUndo: (row: ReviewRow) => void;
}

/** Операции проверки: сначала требующие внимания, затем случайная выборка. */
export function ReviewTable({ view, showAll, ...actions }: RowActions & { view: Review; showAll: boolean }): JSX.Element {
    const allRub = view.items.every((row) => row.currency === 'RUB');

    return (
        <div className="table-responsive">
            <table className="table card-table table-vcenter vf-ops-table vf-review-table">
                <colgroup>
                    <col className="vf-review-col-date" />
                    <col className="vf-review-col-amount" />
                    <col />
                    <col className="vf-review-col-decision" />
                </colgroup>
                <thead className="sticky-top">
                    <tr><th>Дата</th><th className="text-end">Сумма{allRub && ', ₽'}</th><th>Контрагент</th><th>Решение</th></tr>
                </thead>
                <tbody>
                    {sectionsOf(view, showAll).map((section) => (
                        <Fragment key={section.kind}>
                            <tr className="vf-review-group"><td colSpan={4}>{section.title} — {section.count}</td></tr>
                            {section.rows.map((row) => <Row key={row.id} row={row} allRub={allRub} {...actions} />)}
                        </Fragment>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function Row({ row, allRub, busy, ...actions }: RowActions & { row: ReviewRow; allRub: boolean }): JSX.Element {
    const inflow = row.direction === 'INFLOW';
    const counterparty = row.counterparty ?? '—';

    return (
        <tr id={`tx-${row.id}`} className={cn('vf-review-row', row.verdict !== null && 'vf-review-row--decided')} aria-busy={busy.has(row.id)}>
            <td><a className="vf-ops-date" href={ROUTES.show(row.id)}>{formatDateRu(row.occurred_at)}</a></td>
            <td className="text-end vf-ops-amount"><Amount value={row.amount} income={inflow} signed negate={!inflow} currency={allRub ? null : currencySymbol(row.currency)} /></td>
            <td className="vf-review-cell-main">
                <div className="vf-ops-strong vf-review-clip" title={counterparty}>{counterparty}</div>
                {row.description && <div className="vf-ops-sub vf-review-clip" title={row.description}>{row.description}</div>}
                <Reasons reasons={row.reasons} />
            </td>
            <td className="vf-review-verdict">
                {row.verdict === null ? <Undecided row={row} {...actions} /> : <Decided row={row} {...actions} />}
            </td>
        </tr>
    );
}

type CellProps = Omit<RowActions, 'busy'> & { row: ReviewRow };

function Undecided({ row, tree, canWrite, errors, onDecide }: CellProps): JSX.Element {
    const opinion = aiOpinion(row);

    return (
        <Decision
            category={row.category}
            notes={
                <>
                    {row.category !== null && (
                        <>
                            {row.multi_split && <span className="badge bg-secondary-lt">разбивка</span>}
                            <span className="vf-ops-sub">{row.source}{row.ai_agrees && ' · ИИ согласен'}</span>
                            {row.own && <span className="badge bg-yellow-lt" title="Статью последним ставили вы">ставили вы</span>}
                        </>
                    )}
                    {opinion !== null && <span className="vf-ops-sub">ИИ: {opinion}</span>}
                </>
            }
            count={1}
            splitsHref={row.multi_split ? ROUTES.splits(row.id) : undefined}
            suggestions={row.suggestions}
            tree={tree}
            canWrite={canWrite}
            error={errors[row.id]}
            onDecide={(categoryId) => onDecide(row, categoryId)}
        />
    );
}

function Decided({ row, canWrite, errors, onUndo }: CellProps): JSX.Element {
    const corrected = row.verdict === 'corrected';

    return (
        <>
            <div className="vf-review-decided">
                <span className={cn('badge', corrected ? 'bg-blue-lt' : 'bg-green-lt')}>{corrected ? 'Исправлено' : 'Верно'}</span>
                <span className="vf-review-clip" title={row.category ?? undefined}>{row.category}</span>
                {canWrite && <button type="button" className="btn btn-sm btn-link px-0" onClick={() => onUndo(row)}>Отменить</button>}
                <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} ariaLabel="Действия" buttonClassName="btn btn-sm btn-ghost-secondary btn-icon">
                    {() => (
                        <>
                            {corrected && canWrite && <a className="dropdown-item" role="menuitem" href={ROUTES.newRuleFrom(row.id)}>Создать правило</a>}
                            <a className="dropdown-item" role="menuitem" href={ROUTES.show(row.id)}>Открыть операцию</a>
                        </>
                    )}
                </DropdownMenu>
            </div>
            {errors[row.id] !== undefined && <div className="vf-ops-sub text-danger" role="alert">{errors[row.id]}</div>}
        </>
    );
}
