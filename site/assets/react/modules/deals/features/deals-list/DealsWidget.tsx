import { useEffect, useRef, useState } from 'react';
import { FinancialRegistry } from "./FinancialRegistry";
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { totalPages } from '@/react/shared/ui/pagination';
import { DealsView } from './DealsView';
import type { DealPage, DealsPageProps } from './deals.types';
import { appliedChips, readState, toSearch, withFilter } from './filters';
import type { Filters } from './filters';

/** Остров «Сделки»: фильтры и страница — в адресе, список — из `GET /api/deals`. */
function List({ canWrite, statuses, channels }: DealsPageProps): JSX.Element {
    const { state, navigate, hrefFor } = useUrlState(readState, toSearch);
    const { data, loading, error, invalid, denied, reload } = useResource<DealPage>(`/api/deals${toSearch(state)}`);
    const rootRef = useRef<HTMLDivElement>(null);

    // Страница за концом списка — на последнюю непустую, без новой записи в истории.
    useEffect(() => {
        if (!loading && data !== null && data.items.length === 0 && data.total > 0 && state.page > totalPages(data.total, data.limit)) {
            navigate({ filters: state.filters, page: totalPages(data.total, data.limit) }, true);
        }
    }, [data, loading, state, navigate]);

    const setFilters = (filters: Filters): void => navigate({ filters, page: 1 });

    return (
        <div ref={rootRef}>
            <DealsView
                canWrite={canWrite}
                statuses={statuses}
                channels={channels}
                filters={state.filters}
                onChange={setFilters}
                applied={appliedChips(state.filters, statuses, channels).map(({ label, keys }) => {
                    const next = withFilter(state.filters, Object.fromEntries(keys.map((key) => [key, ''])));

                    return { label, href: hrefFor({ filters: next, page: 1 }), onRemove: () => setFilters(next) };
                })}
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

    return <>
        {props.canFinanceRead && <button className="btn mb-3" type="button" onClick={() => toggle(!report)}>{report ? 'Все сделки' : 'Финансовый реестр'}</button>}
        {props.canFinanceRead && report ? <FinancialRegistry /> : <List {...props} />}
    </>;
}
