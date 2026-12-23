import { useUrlState } from '@/react/shared/lib/useUrlState';
import { SkeletonBar, TableSkeleton } from '@/react/shared/ui/Skeleton';
import { API_URLS } from '../common/autoRules.api';
import type { CoverageOperations } from '../common/autoRules.api';
import { periodText } from '../common/format';
import { LoadState } from '../common/LoadState';
import { OPERATIONS_COLUMNS, OperationsTable } from '../common/OperationsTable';
import { PageHeader } from '../common/PageHeader';
import { pageParam, paramCodec, patchParams } from '../common/params';
import { ROUTES } from '../common/routes';
import { useResource } from '@/react/shared/lib/useResource';
import type { CoveragePageProps } from '../types';

const coverageParams = paramCodec(['from', 'to', 'currency', 'direction', 'page'] as const);

/** Операции отчёта о покрытии: показатель — в пути, период, валюта, направление, страница — в адресе. */
export function CoverageOperationsPage({ metric }: CoveragePageProps): JSX.Element {
    const url = useUrlState(coverageParams.read, coverageParams.toSearch);
    const resource = useResource<CoverageOperations>(API_URLS.coverage(metric, coverageParams.toSearch(url.state)));
    const data = resource.data;

    return (
        <>
            <PageHeader
                title={data ? data.metric.label : <SkeletonBar width="medium" />}
                actions={<a className="btn btn-outline-secondary" href={ROUTES.companyQuality(data?.period ?? { from: url.state.from, to: url.state.to })}>К отчёту</a>}
            />
            <div className="container-xl mt-3">
                <LoadState
                    resource={resource}
                    resetHref={ROUTES.coverage(metric)}
                    skeleton={<div className="card"><TableSkeleton label="Загружаю операции" columns={OPERATIONS_COLUMNS} /></div>}
                >
                    {(page) => (
                        <>
                            {/* Направление не выводится — как прежде. */}
                            <p>Период {periodText(page.period.from, page.period.to)}{page.currency && <> · {page.currency}</>}</p>
                            <OperationsTable
                                operations={page.operations}
                                pageHref={(n) => url.hrefFor(patchParams(url.state, { page: pageParam(n) }))}
                                onPage={(n) => url.navigate(patchParams(url.state, { page: pageParam(n) }))}
                            />
                        </>
                    )}
                </LoadState>
            </div>
        </>
    );
}
