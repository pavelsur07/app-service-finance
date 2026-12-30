import type { ReactNode } from 'react';
import { formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { dateTimeRu } from '../operations-pages/format';
import type { Review } from './review.api';

/** Под списком: отклонения месяца, точность источников статьи, закрытые проверки. */
export function Summaries({ view }: { view: Review }): JSX.Element {
    const month = view.months.find(({ key }) => key === view.month)?.label ?? '';

    return (
        <div className="row g-3 mt-1">
            <div className="col-12">
                <SummaryCard className="vf-review-totals" title={`Что изменилось: ${month}`} hint="Статьи с самым большим отклонением от среднего за три предыдущих месяца, ₽." empty={view.totals.length === 0 ? 'Отклонений нет.' : null}>
                    <thead><tr><th>Статья</th><th className="text-end">За месяц</th><th className="text-end">В среднем</th></tr></thead>
                    <tbody>
                        {view.totals.map((line) => (
                            <tr key={`${line.category}-${line.direction}`}>
                                <td>{line.category} <span className="text-secondary">{line.direction === 'INFLOW' ? 'поступления' : 'списания'}</span></td>
                                <td className="text-end vf-num">{formatDecimal(line.amount, 2)}</td>
                                <td className="text-end vf-num">{formatDecimal(line.average, 2)}</td>
                            </tr>
                        ))}
                    </tbody>
                </SummaryCard>
            </div>
            <div className="col-md-6">
                <SummaryCard className="vf-review-accuracy" title="Точность по источникам статьи" hint={`По случайной выборке закрытых проверок за ${view.accuracy_days} дней.`} empty={view.accuracy.length === 0 ? 'Появится после первой закрытой проверки.' : null}>
                    <tbody>
                        {view.accuracy.map((line) => (
                            <tr key={line.source}><td>{line.source}</td><td className="text-end">{line.confirmed} из {line.checked}</td><td className="text-end"><strong>{line.percent}%</strong></td></tr>
                        ))}
                    </tbody>
                </SummaryCard>
            </div>
            <div className="col-md-6">
                <SummaryCard className="vf-review-history" title="Закрытые проверки" empty={view.history.length === 0 ? 'Проверок ещё не было.' : null}>
                    <tbody>
                        {view.history.map((review) => (
                            <tr key={review.id}>
                                <td>{formatDateRu(review.period_from)} — {formatDateRu(review.period_to)}</td>
                                <td>закрыта {dateTimeRu(review.closed_at)}</td>
                                <td className="text-end">
                                    проверено {review.checked}, исправлено {review.corrected}
                                    {review.corrected_amount !== null && ` на ${formatDecimal(review.corrected_amount, 2)} ₽`}
                                    {review.self_checked > 0 && `, сами себя ${review.self_checked}`}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </SummaryCard>
            </div>
        </div>
    );
}

function SummaryCard({ className, title, hint, empty, children }: { className: string; title: string; hint?: string; empty: string | null; children: ReactNode }): JSX.Element {
    return (
        <div className={`card vf-card ${className}`}>
            <div className="card-header"><h2 className="card-title">{title}</h2></div>
            <div className="card-body">
                {hint !== undefined && <div className="text-secondary small mb-2">{hint}</div>}
                {empty !== null ? <div className="text-secondary">{empty}</div> : <div className="table-responsive"><table className="table table-sm card-table vf-table mb-0">{children}</table></div>}
            </div>
        </div>
    );
}
