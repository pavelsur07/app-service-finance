import type { TreeNode } from '@/dds_tree_rows.js';
import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { money } from '../operation/money';
import { ROUTES } from '../transactions-list/transactions.api';
import { Decision, Reasons } from './Decision';
import type { ReviewGroup } from './review.api';

export interface GroupsSectionProps {
    groups: ReviewGroup[];
    tree: readonly TreeNode[];
    busy: ReadonlySet<string>;
    errors: Readonly<Record<string, string>>;
    onDecide: (key: string, group: ReviewGroup, categoryId: string | null) => void;
}

export const groupKey = (group: ReviewGroup): string => `group-${group.operations[0]?.id ?? ''}`;

/** Похожие операции: один вердикт на все операции контрагента с одной статьёй. */
export function GroupsSection({ groups, tree, busy, errors, onDecide }: GroupsSectionProps): JSX.Element {
    return (
        <details className="vf-review-groups" open>
            <summary>Группы — одно решение на все операции контрагента с одной статьёй</summary>
            <div className="table-responsive">
                <table className="table card-table table-vcenter vf-ops-table vf-review-table">
                    <colgroup><col /><col className="vf-review-col-amount" /><col className="vf-review-col-decision" /></colgroup>
                    <thead><tr><th>Контрагент</th><th className="text-end">Сумма</th><th>Решение</th></tr></thead>
                    <tbody>
                        {groups.map((group) => {
                            const key = groupKey(group);
                            const inflow = group.direction === 'INFLOW';
                            const atOnce = group.operations.length;

                            return (
                                <tr key={key} id={key} className="vf-review-groups__row" aria-busy={group.operations.some(({ id }) => busy.has(id))}>
                                    <td className="vf-review-cell-main">
                                        <div className="vf-ops-strong vf-review-clip" title={group.counterparty ?? undefined}>{group.counterparty}</div>
                                        <details className="vf-ops-sub">
                                            <summary>Операций: {group.count}{group.count > atOnce && `, за раз — ${atOnce}`}</summary>
                                            {group.operations.map((op) => (
                                                <div key={op.id} className="vf-review-clip" title={op.description ?? undefined}>
                                                    <a href={ROUTES.show(op.id)}>{formatDateRu(op.occurred_at)}</a>
                                                    {[money(op.amount, group.currency), op.ai_category && `ИИ: ${op.ai_category}`, op.description].filter(Boolean).map((part) => ` · ${part}`)}
                                                </div>
                                            ))}
                                        </details>
                                        <Reasons reasons={group.reasons} />
                                    </td>
                                    <td className="text-end vf-ops-amount"><Amount value={group.amount} income={inflow} signed negate={!inflow} currency={currencySymbol(group.currency)} /></td>
                                    <td className="vf-review-verdict">
                                        <Decision category={group.category} count={atOnce} suggestions={group.suggestions} tree={tree} canWrite error={errors[key]} onDecide={(categoryId) => onDecide(key, group, categoryId)} />
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </details>
    );
}
