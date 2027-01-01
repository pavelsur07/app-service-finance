import { NEW_DEAL } from '../common/dealRoutes.api';
import { listUrl } from './deals.api';
import { useRef, useState } from 'react';
import { FinancialRegistry } from './FinancialRegistry';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { usePageCorrection } from '@/react/shared/lib/usePageCorrection';
import { DealsView } from './DealsView';
import type { DealPage, DealsPageProps } from './deals.types';
import { readState, toSearch } from './filters';
import type { Filters } from './filters';

/** Остров «Сделки»: фильтры и страница — в адресе, список — из `GET /api/deals`. */
function List({ canWrite, statuses, channels, types }: DealsPageProps): JSX.Element {
    const url = useUrlState(readState, toSearch);
    const { state, navigate, hrefFor } = url;
    const list = useResource<DealPage>(listUrl(state));
    const { data, loading, error, invalid, denied, reload } = list;
    const rootRef = useRef<HTMLDivElement>(null);

    usePageCorrection(url, list);

    const setFilters = (filters: Filters): void => navigate({ filters, page: 1 });

    return (
        <div ref={rootRef}>
            <DealsView
                canWrite={canWrite}
                types={types}
                statuses={statuses}
                channels={channels}
                filters={state.filters}
                onChange={setFilters}
                resetHref={hrefFor({ filters: {}, page: 1 })}
                onResetAll={() => setFilters({})}
                data={data}
                loading={loading}
                error={invalid ? 'В адресе страницы неверный фильтр.' : error}
                invalidFilters={invalid}
                onRetry={denied ? null : reload}
                page={state.page}
                pageHref={(page) => hrefFor({ filters: state.filters, page })}
                onPage={(page) => {
                    navigate({ filters: state.filters, page });
                    rootRef.current?.scrollIntoView({ block: 'start' });
                }}
            />
        </div>
    );
}

export function DealsWidget(props: DealsPageProps): JSX.Element {
    const [report, toggle] = useState(false);

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <ol className="breadcrumb">
                        <li className="breadcrumb-item">Сделки</li>
                        <li className="breadcrumb-item active">Реестр сделок</li>
                    </ol>
                    <h1>Сделки</h1>
                    <p className="vf-ops-head__lead">Продажи и услуги с прямыми расходами и маржой по каждой сделке.</p>
                </div>
                <div className="btn-list">
                    {props.canFinanceRead && (
                        <button className="btn" type="button" onClick={() => toggle(!report)}>
                            {report ? 'Все сделки' : 'Финансовый реестр'}
                        </button>
                    )}
                    {props.canWrite && (
                        <a className="btn btn-primary" href={NEW_DEAL}>
                            <i className="ti ti-plus me-1" />
                            Создать сделку
                        </a>
                    )}
                </div>
            </div>
            {props.canFinanceRead && report ? <FinancialRegistry /> : <List {...props} />}
        </>
    );
}
