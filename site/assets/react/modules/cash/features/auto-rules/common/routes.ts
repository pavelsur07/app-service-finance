/** Параметры адреса: пустые значения не пишутся. */
export type Query = Readonly<Record<string, string | number | null | undefined>>;

/** `?a=1&b=2` без пустых значений или пустая строка. */
export function qs(query: Query = {}): string {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(query)) {
        if (value !== null && value !== undefined && value !== '') {
            params.set(key, String(value));
        }
    }
    const search = params.toString();

    return search === '' ? '' : `?${search}`;
}

const BASE = '/cash-transaction-auto-rules';
const seg = encodeURIComponent;

/** Страницы раздела «Автоправила ДДС» (прежние адреса) и карточка операции. */
export const ROUTES = {
    index: (query?: Query): string => `${BASE}/${qs(query)}`,
    newRule: (query?: Query): string => `${BASE}/new${qs(query)}`,
    edit: (id: string, query?: Query): string => `${BASE}/${seg(id)}/edit${qs(query)}`,
    check: (id: string): string => `${BASE}/${seg(id)}/check`,
    quality: (id: string, revision: number, metric: string, query?: Query): string => `${BASE}/${seg(id)}/quality/${revision}/${seg(metric)}${qs(query)}`,
    companyQuality: (query?: Query): string => `${BASE}/quality${qs(query)}`,
    coverage: (metric: string, query?: Query): string => `${BASE}/quality/operations/${seg(metric)}${qs(query)}`,
    candidates: (query?: Query, hash = ''): string => `${BASE}/candidates${qs(query)}${hash}`,
    aliases: (query?: Query): string => `${BASE}/merchant-aliases${qs(query)}`,
    transaction: (id: string): string => `/finance/cash-transactions/${seg(id)}`,
};
