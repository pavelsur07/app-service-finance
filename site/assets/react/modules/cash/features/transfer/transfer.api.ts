import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type Card = Schemas['CashTransferCardResponse'];
export type Leg = Schemas['CashTransferLeg'];
export type FormOptions = Schemas['CashTransferFormResponse'];
export type FormRequest = Schemas['CashTransferFormRequest'];
export type DeletedList = Schemas['CashDeletedTransferListResponse'];
export type DeletedItem = DeletedList['items'][number];

const TRANSFERS = '/api/cash/transfers';

export const API_URLS = {
    form: `${TRANSFERS}/form`,
    card: (id: string): string => `${TRANSFERS}/${id}`,
    deleted: (page: number): string => `${TRANSFERS}/deleted${page > 1 ? `?page=${page}` : ''}`,
};

export const editHref = (id: string): string => `/finance/cash-transfers/${id}/edit`;

/** Изменяющие запросы: токен `cash_api` в X-CSRF-Token. */
export function transferApi(csrfToken: string) {
    return {
        create: (body: FormRequest): Promise<{ id: string }> => apiFetch(TRANSFERS, { method: 'POST', body, csrfToken }),
        update: (id: string, body: FormRequest): Promise<void> => apiFetch(API_URLS.card(id), { method: 'PUT', body, csrfToken }),
        remove: (id: string): Promise<void> => apiFetch(API_URLS.card(id), { method: 'DELETE', csrfToken }),
        restore: (id: string): Promise<void> => apiFetch(`${API_URLS.card(id)}/restore`, { method: 'POST', csrfToken }),
    };
}
