import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type Card = Schemas['CashTransactionCardResponse'];
export type FormOptions = Schemas['CashTransactionFormResponse'];
export type FormRequest = Schemas['CashTransactionFormRequest'];
export type Refunds = Schemas['CashTransactionRefundsResponse'];
export type RefundPl = Schemas['CashRefundPlResponse'];
export type RefundChoice = Schemas['CashRefundPlDecisionRequest']['choice'];
export type SplitRow = Schemas['CashTransactionSplitInput'];

const TRANSACTIONS = '/api/cash/transactions';

export const API_URLS = {
    form: `${TRANSACTIONS}/form`,
    card: (id: string): string => `${TRANSACTIONS}/${id}`,
    refundPl: (id: string): string => `${TRANSACTIONS}/${id}/refund-pl`,
    refunds: (id: string, page: number): string => `${TRANSACTIONS}/${id}/refunds${page > 1 ? `?page=${page}` : ''}`,
};

/** Страницы, на которые ведёт карточка; страницы самих операций — ROUTES списка. */
export const LINKS = {
    refundPl: (id: string): string => `/finance/cash-transactions/${id}/refund-pl`,
    document: (id: string): string => `/documents/${id}`,
    documentEdit: (id: string): string => `/documents/${id}/edit`,
    settlements: (counterpartyId: string): string => `/settlements/counterparties/${counterpartyId}`,
    settlementSource: (id: string): string => `/settlements/sources/cash/${id}`,
};

/** Изменяющие запросы карточки; восстановление и документ ОПиУ — в cashApi списка. */
export function operationApi(csrfToken: string) {
    return {
        create: (body: FormRequest): Promise<{ id: string }> => apiFetch(TRANSACTIONS, { method: 'POST', body, csrfToken }),
        update: (id: string, body: FormRequest): Promise<void> => apiFetch(API_URLS.card(id), { method: 'PUT', body, csrfToken }),
        remove: (id: string): Promise<void> => apiFetch(API_URLS.card(id), { method: 'DELETE', csrfToken }),
        saveSplits: (id: string, rows: SplitRow[]): Promise<void> => apiFetch(`${API_URLS.card(id)}/splits`, { method: 'PUT', body: { rows }, csrfToken }),
        decideRefund: (id: string, choice: RefundChoice, version: string): Promise<void> => apiFetch(API_URLS.refundPl(id), { method: 'POST', body: { choice, version }, csrfToken }),
        linkRefund: (id: string, originalId: string, version: string): Promise<void> => apiFetch(`${API_URLS.card(id)}/refunds`, { method: 'POST', body: { original_id: originalId, version }, csrfToken }),
        unlinkRefund: (id: string, originalId: string): Promise<void> => apiFetch(`${API_URLS.card(id)}/refunds/${originalId}`, { method: 'DELETE', csrfToken }),
    };
}

export type OperationApi = ReturnType<typeof operationApi>;
