import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type Card = Schemas['DocumentCardResponse'];
export type BalancePosting = Schemas['BalanceAccrualPosting'];
export type FormOptions = Schemas['DocumentFormOptionsResponse'];
export type FormRequest = Schemas['DocumentFormRequest'];

const DOCUMENTS = '/api/finance/documents';

export const API_URLS = {
    form: `${DOCUMENTS}/form`,
    card: (id: string): string => `${DOCUMENTS}/${id}`,
    copy: (id: string): string => `${DOCUMENTS}/${id}/copy`,
    balance: (id: string): string => `/api/balance/accruals/documents/${id}`,
};

export const ROUTES = {
    /** Журнал с последними фильтрами. */
    list: '/documents/resume',
    create: '/documents/new',
    show: (id: string): string => `/documents/${id}`,
    edit: (id: string): string => `/documents/${id}/edit`,
    copy: (id: string): string => `/documents/${id}/copy`,
    json: (id: string): string => `/documents/${id}/json`,
    balanceDocument: (id: string): string => `/balance/documents/${id}`,
    cashOperation: (id: string): string => `/finance/cash-transactions/${id}`,
};

export function documentApi(csrfToken: string) {
    return {
        create: (body: FormRequest): Promise<{ id: string }> => apiFetch(DOCUMENTS, { method: 'POST', body, csrfToken }),
        update: (id: string, body: FormRequest): Promise<void> => apiFetch(API_URLS.card(id), { method: 'PUT', body, csrfToken }),
        remove: (id: string): Promise<void> => apiFetch(API_URLS.card(id), { method: 'DELETE', csrfToken }),
    };
}
