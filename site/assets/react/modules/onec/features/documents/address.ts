/** Адрес экрана: имена параметров те же, что у прежней страницы, — старые ссылки открываются. */
export type Tab = 'invoices' | 'statements';

export const PAYMENT_STATUSES = [
    { id: 'not_paid', label: 'Не оплачен' },
    { id: 'partially_paid', label: 'Оплачен частично' },
    { id: 'paid', label: 'Оплачен' },
] as const;

/** Пустая строка — все счета. */
export type PaymentStatus = (typeof PAYMENT_STATUSES)[number]['id'] | '';

export interface InvoiceRef {
    organization: string;
    id: string;
}

export interface DocumentsState {
    tab: Tab;
    status: PaymentStatus;
    cancelled: boolean;
    page: number;
    /** Открытый счёт; null — список. */
    invoice: InvoiceRef | null;
}

export const FIRST_PAGE: DocumentsState = { tab: 'invoices', status: '', cancelled: false, page: 1, invoice: null };

const MAX_PAGE = 1_000_000;

/** Новый отбор — с первой страницы. */
export const withFilter = (state: DocumentsState, patch: Partial<DocumentsState>): DocumentsState => ({ ...state, ...patch, page: 1 });

export const statusLabel = (status: PaymentStatus): string => (PAYMENT_STATUSES.find(({ id }) => id === status)?.label ?? '').toLowerCase();

export function readState(search: string): DocumentsState {
    const params = new URLSearchParams(search);
    if (params.get('tab') === 'statements') {
        return { ...FIRST_PAGE, tab: 'statements' };
    }
    const page = Number.parseInt(params.get('page') ?? '', 10);
    const invoice = params.get('invoice');

    return {
        tab: 'invoices',
        // Незнакомый статус — «Все», как у прежней страницы.
        status: PAYMENT_STATUSES.find(({ id }) => id === params.get('status'))?.id ?? '',
        cancelled: params.get('cancelled') === '1',
        page: Number.isFinite(page) ? Math.min(Math.max(page, 1), MAX_PAGE) : 1,
        invoice: invoice === null ? null : { organization: params.get('organization') ?? '', id: invoice },
    };
}

/** Адрес из состояния: значения по умолчанию не пишутся. */
export function toSearch(state: DocumentsState): string {
    const params = new URLSearchParams();
    if (state.tab === 'statements') {
        params.set('tab', state.tab);
    } else {
        if (state.status !== '') {
            params.set('status', state.status);
        }
        if (state.cancelled) {
            params.set('cancelled', '1');
        }
        if (state.page > 1) {
            params.set('page', String(state.page));
        }
        if (state.invoice !== null) {
            params.set('organization', state.invoice.organization);
            params.set('invoice', state.invoice.id);
        }
    }
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

const api = (connectionId: string): string => `/api/onec/connections/${connectionId}`;

export const invoicesUrl = (connectionId: string, state: DocumentsState): string => `${api(connectionId)}/invoices${toSearch({ ...state, invoice: null })}`;
export const invoiceUrl = (connectionId: string, { organization, id }: InvoiceRef): string => `${api(connectionId)}/invoices/${encodeURIComponent(organization)}/${encodeURIComponent(id)}`;
export const statementsUrl = (connectionId: string): string => `${api(connectionId)}/statements`;

export const settingsHref = (connectionId: string): string => `/onec/connections/${connectionId}`;

/** Другое подключение: вкладка сохраняется, фильтры и страница прежнего — нет. */
export function connectionHref(connectionId: string, tab: Tab): string {
    return `/onec/documents?connection=${connectionId}${tab === 'statements' ? '&tab=statements' : ''}`;
}

/** Операции ДДС, загруженные этой выпиской на привязанный счёт. */
export function operationsHref(moneyAccountId: string, from: string, to: string): string {
    return `/finance/cash-transactions/?${new URLSearchParams({ accountId: moneyAccountId, importSource: 'onec', dateFrom: from, dateTo: to }).toString()}`;
}
