import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { kpiGroups } from './kpi';
import type { SkuReport } from './sku-economics.types';

interface SkuKpiProps {
    report: SkuReport;
    allocated: boolean;
}

export function SkuKpi({ report, allocated }: SkuKpiProps): JSX.Element {
    const { main, extra } = kpiGroups(allocated);
    const period = `${formatDateRu(report.previous_from)} – ${formatDateRu(report.previous_to)}`;
    const cards = (items: typeof main): JSX.Element => (
        <div className="row g-2">
            {items.map(({ key, label }) => {
                const change = report.kpi_change?.[key];

                return (
                    <div key={key} className="col-6 col-xl-3 me-kpi-cell">
                        <div className="card h-100">
                            <div className="card-body p-2 p-sm-3">
                                <div className="text-secondary mb-1">{label}</div>
                                <div className="h2 mb-1"><Amount value={report.total[key]} currency="₽" /></div>
                                {change !== undefined && (
                                    <div className="small d-flex flex-wrap column-gap-2">
                                        <span className="text-secondary">Было <Amount value={report.previous_total[key]} /></span>
                                        <span className="fw-semibold">Δ <Amount value={change} signed /></span>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                );
            })}
        </div>
    );

    return (
        <section aria-label="Сравнение периодов" className="mb-3">
            <div className="text-secondary small mb-2">
                {report.kpi_change === null
                    ? `За ${period} нет операций для сравнения.`
                    : `Изменение в ₽ к периоду ${period}. Возвраты уже учтены в выручке.`}
            </div>
            {cards(main)}
            <details className="mt-2">
                <summary className="text-primary mb-2">Возвраты и расходы</summary>
                {cards(extra)}
            </details>
        </section>
    );
}
