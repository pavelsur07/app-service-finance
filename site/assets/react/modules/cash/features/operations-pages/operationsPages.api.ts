import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type AuditList = Schemas['CashTransactionAuditListResponse'];
export type AuditItem = AuditList['items'][number];
export type DeletedList = Schemas['CashDeletedTransactionListResponse'];
export type DeletedItem = DeletedList['items'][number];
export type AutoRuleRun = Schemas['CashAutoRuleRunResponse'];
export type AutoRuleRunItem = AutoRuleRun['items'][number];
export type AutoRuleRunFilter = AutoRuleRun['filter'];
export interface RecentRuns { items: { id: string; confirmed_at: string }[] }

const RUNS = '/api/cash/auto-rule-runs';
const pageSearch = (page: number): string => page > 1 ? `?page=${page}` : '';

export const API_URLS = {
    audit: (page: number): string => `/api/cash/transactions/audit${pageSearch(page)}`,
    deleted: (page: number): string => `/api/cash/transactions/deleted${pageSearch(page)}`,
    runs: RUNS,
    run: (id: string, page = 1): string => `${RUNS}/${encodeURIComponent(id)}${pageSearch(page)}`,
};

/** «Рассчитать»: сохраняет предпросмотр, операции не меняет. */
export const createRun = (filter: AutoRuleRunFilter, csrfToken: string): Promise<{ id: string }> => apiFetch(RUNS, { method: 'POST', body: filter, csrfToken });

/** Подтверждение; повтор досылает ожидающие операции того же запуска. */
export const confirmRun = (id: string, confirmReplace: boolean, csrfToken: string): Promise<void> => apiFetch(`${API_URLS.run(id)}/confirm`, { method: 'POST', body: { confirm_replace: confirmReplace }, csrfToken });
