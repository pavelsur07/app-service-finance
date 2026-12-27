import { cn } from '@/react/shared/lib/cn';
import { SortLink } from '@/react/shared/ui/SortLink';
import { ariaSort, nextSort } from '@/react/shared/ui/sort';
import { useStickyTable } from '@/react/shared/ui/useStickyTable';
import { isFailed, productTitle } from '../../shared/format';
import type { FactCell, FactRow, SalesPlanPageProps } from '../../shared/types';
import { COLUMNS, GROUPS } from './columns';
import type { Column } from './columns';
import type { Report } from './report.types';
import type { ReportState } from './state';

export interface ReportTableProps {
    report: Report;
    state: ReportState;
    channelLabels: SalesPlanPageProps['channelLabels'];
    onChange: (patch: Partial<ReportState>) => void;
    hrefWith: (patch: Partial<ReportState>) => string;
}

/** Период или товар × план и факт: шапка в два уровня, сортировка вида «Товары», итог по всему отбору. */
export function ReportTable({ report, state, channelLabels, onChange, hrefWith }: ReportTableProps): JSX.Element {
    const listings = report.view === 'listings';
    const cardRef = useStickyTable(`${report.view}|${hrefWith({})}`);
    const header = (column: Column): JSX.Element => {
        const sort = listings ? column.sort : undefined;
        const next = sort === undefined ? null : nextSort(state, sort);

        return (
            <th
                key={column.id}
                scope="col"
                className={cn('text-end', column.narrow && 'me-col-pct')}
                data-column={column.id}
                title={column.title}
                aria-sort={sort === undefined ? undefined : ariaSort(state, sort)}
            >
                {next === null ? column.label : <SortLink active={state.sort === sort} dir={state.dir} href={hrefWith(next)} onSort={() => onChange(next)}>{column.label}</SortLink>}
            </th>
        );
    };

    return (
        <section className="me-table-card" ref={cardRef}>
            <div className="me-table-scroll" data-economics-scroll tabIndex={0} role="region" aria-label="План-факт продаж">
                <table className="table table-vcenter card-table me-table me-sku-table msp-table">
                    <thead>
                        <tr>
                            <th scope="col" className="me-sku-code" rowSpan={2}>{listings ? 'Товар' : 'Период'}</th>
                            {GROUPS.map((group) => (
                                <th key={group.label} scope="colgroup" className="me-col-group text-center" colSpan={group.columns.length} title={group.title}>{group.label}</th>
                            ))}
                        </tr>
                        <tr>{COLUMNS.map(header)}</tr>
                    </thead>
                    <tbody>
                        {report.rows.map((row) => (
                            <tr key={row.listing_id ?? `${row.channel ?? ''}|${row.label}`}>
                                <td className="me-sku-code"><RowTitle row={row} channelLabels={channelLabels} /></td>
                                <Cells cell={row.cell} failed={(value) => isFailed(value, row)} />
                            </tr>
                        ))}
                        <tr className="me-totals">
                            <td className="me-sku-code fw-semibold">Итого{report.without_cost && <>{' '}<WithoutCost /></>}</td>
                            <Cells cell={report.total} failed={() => false} />
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    );
}

interface CellsProps {
    cell: FactCell;
    failed: (completion: string | null) => boolean;
}

function Cells({ cell, failed }: CellsProps): JSX.Element {
    return (
        <>
            {COLUMNS.map((column) => (
                <td
                    key={column.id}
                    className={cn('text-end', column.muted && 'text-secondary', column.completion !== undefined && failed(column.completion(cell)) && 'text-danger fw-semibold')}
                >
                    {column.text(cell)}
                </td>
            ))}
        </>
    );
}

function WithoutCost(): JSX.Element {
    return <span className="badge bg-orange-lt" title="Часть продаж без цены листинга: себестоимость 0, валовая прибыль завышена">нет себестоимости</span>;
}

interface RowTitleProps {
    row: FactRow;
    channelLabels: SalesPlanPageProps['channelLabels'];
}

function RowTitle({ row, channelLabels }: RowTitleProps): JSX.Element {
    const channel = row.channel === null ? null : <span className="badge bg-secondary-lt">{channelLabels[row.channel] ?? row.channel}</span>;
    const title = productTitle(row);
    const subtitle = `SKU ${row.sku ?? ''} · ${row.label}`;

    return (
        <>
            {row.without_listing ? (
                <>
                    <span className="d-block">{channel} Без листинга</span>
                    <span className="d-block text-secondary small">SKU или размер продажи не найден среди листингов</span>
                </>
            ) : row.listing_id !== null ? (
                <>
                    <span className="d-block text-truncate" title={title}>
                        {channel} {title} {row.out_of_plan && <span className="badge bg-yellow-lt">вне плана</span>}
                    </span>
                    <span className="d-block text-truncate text-secondary small" title={subtitle}>{subtitle}</span>
                </>
            ) : row.label}
            {row.without_cost && <>{' '}<WithoutCost /></>}
            {row.maturing && <>{' '}<span className="badge bg-azure-lt" title="Заказы ещё выкупают">дозревает</span></>}
            {row.fact_incomplete && <>{' '}<span className="badge bg-secondary-lt" title="Часть периода без данных маркетплейса">факт неполный</span></>}
        </>
    );
}
