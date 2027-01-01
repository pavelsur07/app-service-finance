import { ApiError, apiFetch } from '@/api/client';
import type { Assigned, AssignRequest, PresetPreview, RuleChange } from './cash.types';

const URL = '/api/balance/cash';

export const RULES_URL = `${URL}/rules`;
export const ACCRUALS_URL = '/api/balance/accruals';
export const accrualTransferUrl = (date: string): string => `${ACCRUALS_URL}/transfer?through=${encodeURIComponent(date)}`;
export const reviewUrl = (groups: number): string => `${URL}?groups=${groups}`;
export const operationUrl = (id: string): string => `${URL}/operations/${encodeURIComponent(id)}`;
export const reconciliationUrl = (date: string): string => `${URL}/reconciliation?date=${encodeURIComponent(date)}`;

/** Страницы, на которые ведёт экран. */
export const PAGES = {
    cash: '/balance/cash',
    opening: '/balance/documents/new',
    newAccount: '/balance/accounts/new',
    sync: '/balance/sync',
    document: (id: string): string => `/balance/documents/${encodeURIComponent(id)}`,
    profitDocument: (id: string): string => `/documents/${encodeURIComponent(id)}`,
    transaction: (id: string): string => `/finance/cash-transactions/${encodeURIComponent(id)}`,
};

interface Revision {
    revision: number;
}

/** Запись настроек от имени открытой страницы. */
export function cashApi(csrfToken: string) {
    const write = <T>(url: string, method: 'POST' | 'PUT', body: object): Promise<T> => apiFetch<T>(url, { method, body, csrfToken });
    const send = <T>(method: 'POST' | 'PUT', path: string, body: object): Promise<T> => write<T>(URL + path, method, body);

    return {
        assign: (body: AssignRequest) => send<Assigned>('POST', '/assignments', body),
        saveRules: (revision: number, changes: RuleChange[]) => send<Revision>('PUT', '/rules', { revision, changes }),
        automation: (revision: number, enabled: boolean) => send<Revision>('POST', '/automation', { revision, enabled }),
        previewPreset: (revision: number, changes: RuleChange[]) => send<PresetPreview>('POST', '/preset/preview', { revision, changes }),
        applyPreset: (revision: number, changes: RuleChange[], digest: string, allowNegative: string[]) => send<Revision>('POST', '/preset/apply', { revision, changes, digest, allowNegative }),
        undoPreset: (revision: number) => send<Revision>('POST', '/preset/undo', { revision }),
        accruals: (revision: number, from: string | null) => write<Revision>(`${ACCRUALS_URL}/automation`, 'POST', { revision, enabled: from !== null, from }),
        transferAccruals: (date: string, digest: string) => write<{ queued: number }>(`${ACCRUALS_URL}/transfer`, 'POST', { date, digest }),
        transfer: (date: string, digest: string) => send<{ queued: number }>('POST', '/reconciliation/transfer', { date, digest }),
    };
}

export type CashApi = ReturnType<typeof cashApi>;

/** Настройки или операции изменились, пока страница была открыта. */
export const isConflict = (error: unknown): boolean => error instanceof ApiError && error.status === 409;
