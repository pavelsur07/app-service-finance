import { useEffect, useRef } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import type { Resource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import type { UrlState } from '@/react/shared/lib/useUrlState';
import { totalPages } from '@/react/shared/ui/pagination';
import { connectionHref, FIRST_PAGE, invoicesUrl, invoiceUrl, readState, statementsUrl, toSearch } from './address';
import type { DocumentsState, InvoiceRef } from './address';
import { DocumentsView } from './DocumentsView';
import type { DocumentsPageProps, InvoiceCard, InvoicePage, StatementPage } from './documents.types';
import { InvoiceCardView } from './InvoiceCardView';
import { InvoiceFilters, InvoicesView } from './InvoicesView';
import { StatementsView } from './StatementsView';

interface InvoicesProps {
    connectionId: string;
    url: UrlState<DocumentsState>;
    /** Переход с прокруткой к началу острова. */
    open: (next: DocumentsState) => void;
}

const retry = ({ denied, notFound, reload }: Resource<unknown>): (() => void) | null => (denied || notFound ? null : reload);

/** Остров «Документы 1С»: вкладка, фильтры и открытый счёт — в адресе, данные — из `/api/onec/connections/{id}/…`. */
export function DocumentsWidget(props: DocumentsPageProps): JSX.Element {
    const url = useUrlState(readState, toSearch);
    const rootRef = useRef<HTMLDivElement>(null);
    const { state, navigate, hrefFor } = url;
    const { connectionId } = props;
    const open = (next: DocumentsState): void => {
        navigate(next);
        rootRef.current?.scrollIntoView({ block: 'start' });
    };

    return (
        <div ref={rootRef}>
            <DocumentsView
                {...props}
                tab={state.tab}
                tabHref={(tab) => hrefFor({ ...FIRST_PAGE, tab })}
                onTab={(tab) => navigate({ ...FIRST_PAGE, tab })}
                filters={state.tab === 'invoices' && state.invoice === null && <InvoiceFilters state={state} onChange={navigate} />}
                onConnection={(id) => window.location.assign(connectionHref(id, state.tab))}
            >
                {state.tab === 'statements' ? (
                    <Statements connectionId={connectionId} />
                ) : state.invoice !== null ? (
                    <Invoice key={`${state.invoice.organization}:${state.invoice.id}`} connectionId={connectionId} url={url} open={open} invoice={state.invoice} />
                ) : (
                    <Invoices connectionId={connectionId} url={url} open={open} />
                )}
            </DocumentsView>
        </div>
    );
}

function Invoices({ connectionId, url: { state, navigate, hrefFor }, open }: InvoicesProps): JSX.Element {
    const list = useResource<InvoicePage>(invoicesUrl(connectionId, state));
    const { data, loading } = list;

    // Страница за концом списка — на последнюю непустую, без новой записи в истории.
    useEffect(() => {
        if (!loading && data !== null && data.items.length === 0 && data.total > 0 && state.page > totalPages(data.total, data.limit)) {
            navigate({ ...state, page: totalPages(data.total, data.limit) }, true);
        }
    }, [data, loading, state, navigate]);

    return (
        <InvoicesView
            state={state}
            hrefFor={hrefFor}
            onChange={navigate}
            onOpen={open}
            data={data}
            loading={loading}
            error={list.error}
            onRetry={retry(list)}
        />
    );
}

function Invoice({ connectionId, url: { state, hrefFor }, open, invoice }: InvoicesProps & { invoice: InvoiceRef }): JSX.Element {
    const card = useResource<InvoiceCard>(invoiceUrl(connectionId, invoice));
    const list = { ...state, invoice: null };

    return (
        <InvoiceCardView
            data={card.data}
            loading={card.loading}
            error={card.notFound ? 'Счёт не найден.' : card.error}
            onRetry={retry(card)}
            backHref={hrefFor(list)}
            onBack={() => open(list)}
        />
    );
}

function Statements({ connectionId }: { connectionId: string }): JSX.Element {
    const list = useResource<StatementPage>(statementsUrl(connectionId));

    return <StatementsView connectionId={connectionId} data={list.data} loading={list.loading} error={list.error} onRetry={retry(list)} />;
}
