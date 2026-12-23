import { useUrlState } from '@/react/shared/lib/useUrlState';
import { SkeletonBar, TableSkeleton } from '@/react/shared/ui/Skeleton';
import { API_URLS } from '../common/autoRules.api';
import type { RuleQuality } from '../common/autoRules.api';
import { formatNumber, formatPercent, periodText } from '../common/format';
import { BlockSkeleton, LoadState } from '../common/LoadState';
import { OPERATIONS_COLUMNS, OperationsTable } from '../common/OperationsTable';
import { PageHeader } from '../common/PageHeader';
import { pageParam, paramCodec, patchParams } from '../common/params';
import { ROUTES } from '../common/routes';
import { useResource } from '@/react/shared/lib/useResource';
import type { QualityPageProps } from '../types';

const qualityParams = paramCodec(['from', 'to', 'page'] as const);

/** «Качество версии правила»: показатель и версия — в пути, период и страница — в адресе. */
export function RuleQualityPage({ ruleId, revision, metric, canWrite }: QualityPageProps): JSX.Element {
    const url = useUrlState(qualityParams.read, qualityParams.toSearch);
    const resource = useResource<RuleQuality>(API_URLS.quality(ruleId, revision, metric, qualityParams.toSearch(url.state)));
    const data = resource.data;
    const dates = data ? data.period : { from: url.state.from, to: url.state.to };

    return (
        <>
            <PageHeader
                title={data ? `${data.rule.name} · версия ${data.revision}` : <SkeletonBar width="medium" />}
                actions={
                    <div className="btn-list">
                        {data?.can_search_exclusion && canWrite && (
                            <a className="btn btn-outline-primary" href={ROUTES.candidates({ rule: ruleId }, '#phrase-search')}>Найти исключение для правила</a>
                        )}
                        <a className="btn btn-outline-secondary" href={ROUTES.index({ ...dates, status: 'all' })}>К правилам</a>
                    </div>
                }
            />
            <div className="container-xl mt-3">
                <LoadState
                    resource={resource}
                    resetHref={ROUTES.quality(ruleId, revision, metric)}
                    skeleton={<><BlockSkeleton label="Загружаю показатели" /><div className="card"><TableSkeleton label="Загружаю операции" columns={OPERATIONS_COLUMNS} rows={5} /></div></>}
                >
                    {(quality) => (
                        <RuleQualityView
                            quality={quality}
                            pageHref={(page) => url.hrefFor(patchParams(url.state, { page: pageParam(page) }))}
                            onPage={(page) => url.navigate(patchParams(url.state, { page: pageParam(page) }))}
                        />
                    )}
                </LoadState>
            </div>
        </>
    );
}

export interface RuleQualityViewProps {
    quality: RuleQuality;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
}

/** Бывший `quality.html.twig`: вкладки показателей, точность, операции. */
export function RuleQualityView({ quality, pageHref, onPage }: RuleQualityViewProps): JSX.Element {
    const { period } = quality;

    return (
        <>
            <h2>{quality.metric.label}</h2>
            <p>Период {periodText(period.from, period.to)}.{quality.period_note && <> {quality.period_note}</>}</p>
            <ul className="list-inline mb-2">
                {quality.tabs.map((tab) => (
                    <li key={tab.value} className="list-inline-item mb-1">
                        <a href={ROUTES.quality(quality.rule.id, quality.revision, tab.value, period)} aria-current={tab.current ? 'page' : undefined}>
                            {tab.short_label} · {formatNumber(tab.count)}
                        </a>
                    </li>
                ))}
            </ul>
            <dl className="d-flex flex-wrap gap-3 mb-3">
                <div>
                    <dt>Проверенная точность</dt>
                    <dd>{formatPercent(quality.verified_accuracy)} · проверено {formatNumber(quality.checked)}</dd>
                </div>
                <div>
                    <dt>Доля исправлений</dt>
                    <dd>{formatPercent(quality.correction_rate)}</dd>
                </div>
            </dl>
            <OperationsTable operations={quality.operations} pageHref={pageHref} onPage={onPage} />
        </>
    );
}
