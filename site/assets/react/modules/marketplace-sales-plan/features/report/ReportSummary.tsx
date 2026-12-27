import { formatDateRu } from '@/react/shared/period/periodPresets';
import { count, money, percent } from '../../shared/format';
import type { Figures, SalesPlanPageProps } from '../../shared/types';
import type { Report } from './report.types';

export interface ReportSummaryProps {
    report: Report;
    channelLabels: SalesPlanPageProps['channelLabels'];
}

const pair = (figures: Figures): string => `${count(figures.qty)} / ${money(figures.amount, 0)}`;

/** Над таблицей: предупреждения о неполном факте и показатели «к дате». */
export function ReportSummary({ report, channelLabels }: ReportSummaryProps): JSX.Element {
    const late = report.fact_since.filter(({ since }) => since === null || since > report.from);
    const completion = report.to_date.qty_completion;
    const cards = [
        { label: 'План к дате, шт / ₽', value: pair(report.to_date.plan) },
        { label: 'Факт к дате, шт / ₽', value: pair(report.to_date.fact) },
        { label: 'Выполнение к дате, шт', value: completion === null ? '—' : `${percent(completion)} %` },
        { label: 'Дозревает дней', value: count(report.maturing_days) },
    ];

    return (
        <>
            {late.length > 0 && (
                <div className="alert alert-warning mb-3" role="status">
                    <div>
                        {late.map(({ channel, since }) => (
                            <p key={channel} className="mb-1">
                                {since === null ? `Факт ${channelLabels[channel] ?? channel} ещё не загружен.` : `Факт ${channelLabels[channel] ?? channel} есть с ${formatDateRu(since)}.`}
                            </p>
                        ))}
                        <p className="mb-0 text-secondary">Раньше этой даты — нет данных, а не невыполнение плана.</p>
                    </div>
                </div>
            )}
            {report.gap_days > 0 && (
                <div className="alert alert-warning mb-3" role="status">
                    <div>Факт за {count(report.gap_days)} дн. периода ещё не обработан: строки с ними помечены «факт неполный» и не подсвечиваются.</div>
                </div>
            )}
            <div className="row row-cards mb-3">
                {cards.map((card) => (
                    <div key={card.label} className="col-sm-6 col-lg-3">
                        <div className="card card-sm">
                            <div className="card-body">
                                <div className="text-secondary">{card.label}</div>
                                <div className="h3 mb-0">{card.value}</div>
                            </div>
                        </div>
                    </div>
                ))}
            </div>
        </>
    );
}
