import { navClick } from '@/react/shared/lib/navClick';
import { useStickyTable } from '@/react/shared/ui/useStickyTable';
import { count, money, productTitle } from '../../shared/format';
import type { Figures, SalesPlanPageProps } from '../../shared/types';
import type { PlanPage, PlanRow } from './plan.types';

export interface PlanTableProps {
    plan: PlanPage;
    channelLabels: SalesPlanPageProps['channelLabels'];
    canWrite: boolean;
    selected: ReadonlySet<string>;
    onSelect: (ids: ReadonlySet<string>) => void;
    onOpen: (listingId: string) => void;
    hrefForListing: (listingId: string) => string;
}

const COLUMNS = [
    { label: 'Прод., шт', title: 'Продажи по плану, шт', narrow: true, text: (plan: Figures): string => count(plan.qty) },
    { label: 'Ср. чек, ₽', title: 'Средний чек по плану до СПП, ₽', narrow: false, text: (plan: Figures): string => money(plan.average_check, 2) },
    { label: 'Сумма, ₽', title: 'Продажи по плану до СПП, ₽', narrow: false, text: (plan: Figures): string => money(plan.amount, 2) },
    { label: 'Себест. ед., ₽', title: 'Себестоимость единицы, ₽', narrow: false, text: (plan: Figures): string => money(plan.unit_cost, 2) },
    { label: 'ВП, ₽', title: 'Валовая прибыль по плану: сумма − себестоимость, ₽', narrow: false, text: (plan: Figures): string => money(plan.gross_profit, 2) },
] as const;

/** План месяца по листингам: ссылка на товаре открывает дни, флажки — для «Заполнить месяц». */
export function PlanTable({ plan, channelLabels, canWrite, selected, onSelect, onOpen, hrefForListing }: PlanTableProps): JSX.Element {
    const cardRef = useStickyTable('plan');
    const toggle = (id: string): void => {
        const next = new Set(selected);
        if (!next.delete(id)) {
            next.add(id);
        }
        onSelect(next);
    };

    return (
        <section className="me-table-card" ref={cardRef}>
            <div className="me-table-scroll" data-economics-scroll tabIndex={0} role="region" aria-label="План продаж за месяц">
                <table className="table table-vcenter card-table me-table me-sku-table msp-table">
                    <thead>
                        <tr>
                            <th scope="col" className="me-sku-code">Товар</th>
                            {COLUMNS.map((column) => (
                                <th key={column.label} scope="col" className={column.narrow ? 'text-end me-col-pct' : 'text-end'} title={column.title}>{column.label}</th>
                            ))}
                            <th scope="col" className="text-end me-col-pct" title="Дней в плане">Дней</th>
                        </tr>
                    </thead>
                    <tbody>
                        {plan.rows.map((row) => (
                            <tr key={row.listing_id}>
                                <td className="me-sku-code">
                                    <ProductCell
                                        row={row}
                                        channel={channelLabels[row.channel] ?? row.channel}
                                        checked={canWrite ? selected.has(row.listing_id) : null}
                                        onToggle={() => toggle(row.listing_id)}
                                        href={hrefForListing(row.listing_id)}
                                        onOpen={() => onOpen(row.listing_id)}
                                    />
                                </td>
                                {COLUMNS.map((column) => (
                                    <td key={column.label} className={row.plan.qty === 0 ? 'text-end text-secondary' : 'text-end'}>{row.plan.qty === 0 ? '—' : column.text(row.plan)}</td>
                                ))}
                                <td className={row.plan.qty === 0 ? 'text-end text-secondary' : 'text-end'}>{row.plan.qty === 0 ? '—' : row.days}</td>
                            </tr>
                        ))}
                        <tr className="me-totals">
                            <td className="me-sku-code fw-semibold">Итого · листингов {count(plan.total_rows)}</td>
                            {COLUMNS.map((column) => <td key={column.label} className="text-end">{column.text(plan.total)}</td>)}
                            <td />
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    );
}

interface ProductCellProps {
    row: PlanRow;
    channel: string;
    /** `null` — без права записи: флажка нет. */
    checked: boolean | null;
    onToggle: () => void;
    href: string;
    onOpen: () => void;
}

function ProductCell({ row, channel, checked, onToggle, href, onOpen }: ProductCellProps): JSX.Element {
    const title = productTitle(row);
    const subtitle = [`SKU ${row.sku}`, row.name ?? ''].filter((part) => part !== '').join(' · ');

    return (
        <>
            <span className="d-block text-truncate" title={title}>
                {checked !== null && <input className="form-check-input me-1" type="checkbox" checked={checked} onChange={onToggle} aria-label={`Отметить ${title}`} />}
                <span className="badge bg-secondary-lt">{channel}</span>{' '}
                <a href={href} onClick={navClick(onOpen)}>{title}</a>
                {!row.is_active && <>{' '}<span className="badge bg-warning-lt">архив</span></>}
            </span>
            <span className="d-block text-truncate text-secondary small" title={subtitle}>{subtitle}</span>
        </>
    );
}
