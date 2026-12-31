import { Fragment } from 'react';
import { CategoryNameCell } from '@/react/shared/category-tree/CategoryNameCell';
import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { formatChange, formatMinor } from '../common/money';
import type { Report } from './report.types';
import { changeOf } from './reportTree';
import type { ReportSection } from './reportTree';
import { articleUrl } from './reportUrl';

export interface ReportTableProps {
    report: Report;
    sections: readonly ReportSection[];
    onToggle: (id: string) => void;
}

/** Дерево «Актив» и «Пассив»: остаток, остаток на дату сравнения и изменение. */
export function ReportTable({ report, sections, onToggle }: ReportTableProps): JSX.Element {
    const { digits, compare } = report;
    const symbol = currencySymbol(report.currency ?? '');

    return (
        <table className="table card-table table-vcenter vf-cat-table">
            <thead>
                <tr>
                    <th>Статья</th>
                    <th className="vf-br-n">{`${formatDateRu(report.date)}, ${symbol}`}</th>
                    {compare !== null && <th className="vf-br-n vf-br-was">{`${formatDateRu(compare.date)}, ${symbol}`}</th>}
                    {compare !== null && <th className="vf-br-n vf-br-c">{`Изменение, ${symbol}`}</th>}
                </tr>
            </thead>
            <tbody>
                {sections.map((section) => (
                    <Fragment key={section.side}>
                        <tr className="vf-cat-row is-subtotal vf-br-side" data-side={section.side}>
                            <td><div className="vf-cat-cell"><div className="vf-cat-main"><span className="vf-cat-name">{section.name}</span></div></div></td>
                            <Amounts now={section.now} was={section.was} digits={digits} compared={compare !== null} href={null} />
                        </tr>
                        {section.rows.map((row) => (
                            <tr key={row.item.id} data-article={row.item.id} className={cn('vf-cat-row', row.childCount > 0 && 'is-subtotal')}>
                                <CategoryNameCell row={row} searching={false} href={articleUrl(row.item.id, report)} countTitle={null} onToggle={() => onToggle(row.item.id)} />
                                <Amounts now={row.item.now} was={row.item.was} digits={digits} compared={compare !== null} href={articleUrl(row.item.id, report)} />
                            </tr>
                        ))}
                    </Fragment>
                ))}
            </tbody>
        </table>
    );
}

interface AmountsProps {
    now: bigint;
    was: bigint | null;
    digits: number;
    /** Выбрана дата сравнения: колонки есть, даже если данных на неё нет. */
    compared: boolean;
    /** Движения за период; null — итог стороны. */
    href: string | null;
}

function Amounts({ now, was, digits, compared, href }: AmountsProps): JSX.Element {
    const change = changeOf({ now, was });
    const text = change === null ? '—' : formatChange(change, digits);

    return (
        <>
            <td className={cn('vf-br-n', now === 0n && 'is-zero')}>
                {formatMinor(now, digits)}
                {change !== null && <span className="vf-br-mob">{text}</span>}
            </td>
            {compared && <td className="vf-br-n vf-br-was">{was === null ? '—' : formatMinor(was, digits)}</td>}
            {compared && (
                <td className={cn('vf-br-n vf-br-c', change === null && 'is-zero')}>
                    {change === null || href === null ? text : <a className="vf-br-link" href={href} title="Движения за период">{text}</a>}
                </td>
            )}
        </>
    );
}
