import { useMemo } from 'react';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { currencySymbol } from '@/react/shared/format/amount';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { defaultPeriod } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { API_URLS } from '../common/autoRules.api';
import type { CompanyQuality } from '../common/autoRules.api';
import { formatDateRu, formatNumber, formatPercent } from '../common/format';
import { LoadState } from '../common/LoadState';
import { PageHeader } from '../common/PageHeader';
import { paramCodec } from '../common/params';
import { ROUTES } from '../common/routes';
import { useResource } from '@/react/shared/lib/useResource';

const periodParams = paramCodec(['from', 'to'] as const);
const COVERAGE_COLUMNS = ['Валюта и направление', 'Допустимые операции', 'Статья от автоправила', 'Доля операций', 'Доля суммы', 'Источник неясен'] as const;

/** «Качество автоправил ДДС»: покрытие по валютам и направлениям, расчёты за период. */
export function CompanyQualityPage(): JSX.Element {
    const url = useUrlState(periodParams.read, periodParams.toSearch);
    const resource = useResource<CompanyQuality>(API_URLS.companyQuality(periodParams.toSearch(url.state)));
    const fallback = useMemo(() => defaultPeriod(), []);
    const data = resource.data;
    const dates = {
        from: url.state.from ?? data?.period.from ?? fallback.from,
        to: url.state.to ?? data?.period.to ?? fallback.to,
    };

    return (
        <>
            <PageHeader title="Качество автоправил ДДС" actions={<a className="btn btn-outline-secondary" href={ROUTES.index(data?.period ?? url.state)}>К правилам</a>} />
            <div className="container-xl mt-3">
                <div className="mb-4 d-flex flex-wrap gap-2">
                    <PeriodFilter from={dates.from} to={dates.to} disabled={resource.loading} resetLabel="По умолчанию" onReset={() => url.navigate({})} onChange={(from, to) => (from === url.state.from && to === url.state.to ? resource.reload() : url.navigate({ from, to }))} />
                </div>
                <LoadState
                    resource={resource}
                    resetHref={ROUTES.companyQuality()}
                    skeleton={<div className="card"><TableSkeleton label="Загружаю отчёт о качестве" columns={COVERAGE_COLUMNS} rows={4} /></div>}
                >
                    {(quality) => <CompanyQualityView quality={quality} />}
                </LoadState>
            </div>
        </>
    );
}

export interface CompanyQualityViewProps {
    quality: CompanyQuality;
}

/** Бывший `company_quality.html.twig`. */
export function CompanyQualityView({ quality }: CompanyQualityViewProps): JSX.Element {
    const { period, evaluation } = quality;

    return (
        <>
            <section className="mb-4" aria-labelledby="coverage-title">
                <h2 id="coverage-title">Покрытие по дате платежа</h2>
                <div className="card table-responsive">
                    <table className="table table-vcenter mb-0">
                        <thead>
                            <tr>
                                {COVERAGE_COLUMNS.map((column, i) => <th key={column} scope="col" className={i > 0 ? 'text-end' : undefined}>{column}</th>)}
                            </tr>
                        </thead>
                        <tbody>
                            {quality.coverage.map((row) => {
                                const scope = { ...period, currency: row.currency, direction: row.direction };
                                const symbol = currencySymbol(row.currency);

                                return (
                                    <tr key={`${row.currency}-${row.direction}`}>
                                        <th scope="row">{row.currency} · {row.direction_label}</th>
                                        <td className="text-end">
                                            <a href={ROUTES.coverage('eligible', scope)}>{formatNumber(row.eligible)}</a>
                                            <div className="text-secondary"><Amount value={row.eligible_amount} currency={symbol} /></div>
                                        </td>
                                        <td className="text-end">
                                            <a href={ROUTES.coverage('covered', scope)}>{formatNumber(row.covered)}</a>
                                            <div className="text-secondary"><Amount value={row.covered_amount} currency={symbol} /></div>
                                        </td>
                                        <td className="text-end">{formatPercent(row.count_rate ?? 0)}</td>
                                        <td className="text-end">{formatPercent(row.amount_rate)}</td>
                                        <td className="text-end"><a href={ROUTES.coverage('unattributed', scope)}>{formatNumber(row.unattributed)}</a></td>
                                    </tr>
                                );
                            })}
                            {quality.coverage.length === 0 && <tr><td colSpan={6} className="text-secondary">За этот период нет допустимых операций.</td></tr>}
                        </tbody>
                    </table>
                </div>
            </section>

            <section aria-labelledby="evaluation-title">
                <h2 id="evaluation-title">Расчёты за период</h2>
                {!evaluation.has_data || evaluation.observed_since === null ? (
                    <p className="text-secondary">За этот период нет данных о расчётах.</p>
                ) : (
                    <>
                        <p className="text-secondary">Уникальные операции по каждому исходу за выбранный период. Наблюдение с {formatDateRu(evaluation.observed_since)}.</p>
                        <ul className="list-group">
                            {([
                                ['observed', 'Операции в наблюдении', evaluation.observed],
                                ['no_match', 'Без подходящего правила статьи', evaluation.no_match],
                                ['category_conflict', 'С конфликтом статьи', evaluation.category_conflict],
                            ] as const).map(([metric, label, count]) => (
                                <li key={metric} className="list-group-item">
                                    <a href={ROUTES.coverage(metric, period)}>{label}</a>
                                    <strong className="float-end">{formatNumber(count)}</strong>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </section>
        </>
    );
}
