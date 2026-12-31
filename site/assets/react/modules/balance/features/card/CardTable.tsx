import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { formatChange, formatMinor } from '../common/money';
import { balanceLabels, cardUrl } from '../common/periods';
import { PAGES } from '../document/document.api';
import { kindText } from '../journal/JournalTable';
import type { Card, CardMove } from './card.types';

/** «Поставщики, Касса и ещё 2». */
export const counterpartsText = ({ counterparts, moreCounterparts }: Pick<CardMove, 'counterparts' | 'moreCounterparts'>): string =>
    `${counterparts.join(', ')}${moreCounterparts > 0 ? ` и ещё ${moreCounterparts}` : ''}` || '—';

export interface CardTableProps {
    card: Card;
    /** У статьи — колонка со счётом строки. */
    withAccount: boolean;
    /** Последняя строка списка без отбора — остаток на начало. */
    withOpening: boolean;
}

/** Движения сверху свежие; остаток — после всего документа. */
export function CardTable({ card, withAccount, withOpening }: CardTableProps): JSX.Element {
    const { digits } = card;
    const symbol = currencySymbol(card.currency ?? '');

    return (
        <table className="table card-table vf-cd-table">
            <thead>
                <tr>
                    <th className="vf-cd-c-date">Дата</th>
                    <th>Документ</th>
                    {withAccount && <th className="vf-cd-c-acc">Счёт</th>}
                    <th className="vf-cd-c-to">С каким счётом</th>
                    <th className="vf-cd-c-sum">{`Изменение, ${symbol}`}</th>
                    <th className="vf-cd-c-bal">{`Остаток после, ${symbol}`}</th>
                </tr>
            </thead>
            <tbody>
                {card.rows.map((row) => (
                    <tr key={row.id} data-move={row.id}>
                        <td className="vf-cd-c-date">{formatDateRu(row.date)}</td>
                        <td className="vf-cd-c-why">
                            <a className="vf-bj-no" href={PAGES.document(row.documentId)}>{`№ ${row.number}`}</a>{' '}
                            <span className={row.reason.trim() === '' ? 'text-secondary' : undefined}>{row.reason.trim() === '' ? 'Без основания' : row.reason}</span>
                            <div className="vf-bj-sub">{kindText(row)}<span className="vf-cd-m">{` · ${counterpartsText(row)}`}</span></div>
                        </td>
                        {withAccount && <td className="vf-cd-c-acc">{row.account}</td>}
                        <td className="vf-cd-c-to">{counterpartsText(row)}</td>
                        <td className="vf-cd-c-sum">{formatChange(BigInt(row.change), digits)}</td>
                        <td className="vf-cd-c-bal">{formatMinor(BigInt(row.balance), digits)}</td>
                    </tr>
                ))}
                {withOpening && (
                    <tr className="vf-cd-start">
                        <td className="vf-cd-c-date" />
                        <td>{`Остаток на начало ${formatDateRu(card.effectiveFrom ?? card.from)}`}</td>
                        {withAccount && <td className="vf-cd-c-acc" />}
                        <td className="vf-cd-c-to" />
                        <td className="vf-cd-c-sum" />
                        <td className="vf-cd-c-bal">{formatMinor(BigInt(card.amounts.opening), digits)}</td>
                    </tr>
                )}
            </tbody>
        </table>
    );
}

/** «Счета статьи»: остатки и обороты каждого счёта, включая вложенные статьи. */
export function CardAccounts({ card }: { card: Card }): JSX.Element {
    const { digits } = card;
    const symbol = currencySymbol(card.currency ?? '');
    const [opening, closing] = balanceLabels(card.effectiveFrom ?? card.from, card.to);
    const turnover = (minor: bigint): string => (minor === 0n ? '—' : formatChange(minor, digits));
    if (card.accounts.length === 0) {
        return (
            <div className="vf-ops-empty">
                <div className="vf-ops-empty__title">Счетов нет</div>
                <div className="vf-ops-empty__hint">В этой статье пока нет счетов учёта.</div>
            </div>
        );
    }

    return (
        <table className="table card-table table-vcenter vf-cd-table vf-cd-accs">
            <thead>
                <tr>
                    <th>Счёт</th>
                    <th className="vf-cd-c-bal">{`${opening}, ${symbol}`}</th>
                    <th className="vf-cd-c-bal">{`Увеличение, ${symbol}`}</th>
                    <th className="vf-cd-c-bal">{`Уменьшение, ${symbol}`}</th>
                    <th className="vf-cd-c-bal">{`${closing}, ${symbol}`}</th>
                </tr>
            </thead>
            <tbody>
                {card.accounts.map(({ id, name, archived, amounts }) => (
                    <tr key={id} data-account={id}>
                        <td>
                            <a className="vf-bj-no" href={cardUrl('accounts', id, card)}>{name}</a>
                            {archived && <span className="badge vf-status bg-secondary-lt ms-1">В архиве</span>}
                        </td>
                        <td className="vf-cd-c-bal"><span className="vf-cd-l">На начало </span>{formatMinor(BigInt(amounts.opening), digits)}</td>
                        <td className="vf-cd-c-bal"><span className="vf-cd-l">Увеличение </span>{turnover(BigInt(amounts.increase))}</td>
                        <td className="vf-cd-c-bal"><span className="vf-cd-l">Уменьшение </span>{turnover(-BigInt(amounts.decrease))}</td>
                        <td className="vf-cd-c-bal"><span className="vf-cd-l">На конец </span>{formatMinor(BigInt(amounts.closing), digits)}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}
