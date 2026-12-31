import { Fragment } from 'react';
import { CategoryNameCell } from '@/react/shared/category-tree/CategoryNameCell';
import type { TreeRow } from '@/react/shared/category-tree/tree';
import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { formatChange, formatMinor } from '../common/money';
import { cardUrl } from '../common/periods';
import type { Movements, Turnover } from './movements.types';
import type { MovementsNode, MovementsSection } from './movementsTree';

export interface MovementsTableProps {
    movements: Movements;
    sections: readonly MovementsSection[];
    /** Плоский список найденных счетов; null — поиска нет. */
    found: readonly TreeRow<MovementsNode>[] | null;
    onToggle: (id: string) => void;
}

/** Остатки и обороты: стороны, группы и счета. */
export function MovementsTable({ movements, sections, found, onToggle }: MovementsTableProps): JSX.Element {
    const symbol = currencySymbol(movements.currency ?? '');
    const row = (tree: TreeRow<MovementsNode>): JSX.Element => {
        const { item } = tree;
        const account = item.kind === 'account';

        return (
            <tr key={item.id} data-row={item.id} className={cn('vf-cat-row', account ? 'vf-mv-acc' : 'is-subtotal')}>
                <CategoryNameCell row={tree} searching={false} href={account ? cardUrl('accounts', item.id, movements) : null} countTitle={null} onToggle={() => onToggle(item.id)}>
                    {item.archived && <span className="badge vf-status bg-secondary-lt">В архиве</span>}
                    {account && item.articleName !== null && !sameName(item.articleName, item.name) && <div className="vf-mv-sub w-100">{item.articleName}</div>}
                    <PhoneTurnover amounts={item.amounts} digits={movements.digits} />
                </CategoryNameCell>
                <Amounts amounts={item.amounts} digits={movements.digits} hrefFor={account ? (direction) => cardUrl('accounts', item.id, movements, direction) : null} />
            </tr>
        );
    };

    return (
        <table className="table card-table table-vcenter vf-cat-table">
            <thead>
                <tr>
                    <th>Счёт</th>
                    <th className="vf-mv-n vf-mv-a">{`На ${formatDateRu(movements.effectiveFrom ?? movements.from)}, ${symbol}`}</th>
                    <th className="vf-mv-n vf-mv-t">{`Увеличение, ${symbol}`}</th>
                    <th className="vf-mv-n vf-mv-t">{`Уменьшение, ${symbol}`}</th>
                    <th className="vf-mv-n vf-mv-c">{`Изменение, ${symbol}`}</th>
                    <th className="vf-mv-n vf-mv-z">{`На ${formatDateRu(movements.to)}, ${symbol}`}</th>
                </tr>
            </thead>
            <tbody>
                {found !== null ? found.map(row) : sections.map((section) => (
                    <Fragment key={section.side}>
                        <tr className="vf-cat-row is-subtotal vf-br-side" data-side={section.side}>
                            <td><div className="vf-cat-cell"><div className="vf-cat-main"><span className="vf-cat-name">{section.name}</span><PhoneTurnover amounts={section.amounts} digits={movements.digits} /></div></div></td>
                            <Amounts amounts={section.amounts} digits={movements.digits} hrefFor={null} />
                        </tr>
                        {section.rows.map(row)}
                    </Fragment>
                ))}
            </tbody>
        </table>
    );
}

const sameName = (a: string, b: string): boolean => a.trim().toLowerCase() === b.trim().toLowerCase();

const signedText = (minor: bigint, digits: number): string => (minor === 0n ? '—' : formatChange(minor, digits));

/** На телефоне колонок оборотов нет: они второй строкой под названием. */
function PhoneTurnover({ amounts, digits }: { amounts: Turnover; digits: number }): JSX.Element {
    const turnovers = [BigInt(amounts.increase), -BigInt(amounts.decrease)].filter((minor) => minor !== 0n);

    return <div className="vf-mv-mob">{turnovers.map((minor) => signedText(minor, digits)).join(' / ') || 'без движений'}</div>;
}

interface AmountsProps {
    amounts: Turnover;
    digits: number;
    /** Карточка с движениями одного знака; null — у сумм группы и стороны её нет. */
    hrefFor: ((direction: 'increase' | 'decrease') => string) | null;
}

function Amounts({ amounts, digits, hrefFor }: AmountsProps): JSX.Element {
    const [opening, increase, decrease, closing] = [BigInt(amounts.opening), BigInt(amounts.increase), -BigInt(amounts.decrease), BigInt(amounts.closing)];
    const change = closing - opening;
    const signed = (minor: bigint): string => signedText(minor, digits);
    const turnover = (minor: bigint, direction: 'increase' | 'decrease', title: string): JSX.Element => (
        <td className={cn('vf-mv-n vf-mv-t', minor === 0n && 'is-zero')}>
            {minor === 0n || hrefFor === null ? signed(minor) : <a className="vf-br-link" href={hrefFor(direction)} title={title}>{signed(minor)}</a>}
        </td>
    );

    return (
        <>
            <td className={cn('vf-mv-n vf-mv-a', opening === 0n && 'is-zero')}>{formatMinor(opening, digits)}</td>
            {turnover(increase, 'increase', 'Показать увеличения')}
            {turnover(decrease, 'decrease', 'Показать уменьшения')}
            <td className={cn('vf-mv-n vf-mv-c', change === 0n && 'is-zero')}>{signed(change)}</td>
            <td className={cn('vf-mv-n vf-mv-z', closing === 0n && 'is-zero')}>{formatMinor(closing, digits)}</td>
        </>
    );
}
