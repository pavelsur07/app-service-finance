import { ApiError, apiFetch } from '@/api/client';
import type { Assigned, AssignRequest, PresetPreview, RuleChange } from './cash.types';

const URL = '/api/balance/cash';

export const RULES_URL = `${URL}/rules`;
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
    transaction: (id: string): string => `/finance/cash-transactions/${encodeURIComponent(id)}`,
};

interface Revision {
    revision: number;
}

/** Запись настроек от имени открытой страницы. */
export function cashApi(csrfToken: string) {
    const send = <T>(method: 'POST' | 'PUT', path: string, body: object): Promise<T> => apiFetch<T>(URL + path, { method, body, csrfToken });

    return {
        assign: (body: AssignRequest) => send<Assigned>('POST', '/assignments', body),
        saveRules: (revision: number, changes: RuleChange[]) => send<Revision>('PUT', '/rules', { revision, changes }),
        automation: (revision: number, enabled: boolean) => send<Revision>('POST', '/automation', { revision, enabled }),
        previewPreset: (revision: number, changes: RuleChange[]) => send<PresetPreview>('POST', '/preset/preview', { revision, changes }),
        applyPreset: (revision: number, changes: RuleChange[], digest: string) => send<Revision>('POST', '/preset/apply', { revision, changes, digest }),
        undoPreset: (revision: number) => send<Revision>('POST', '/preset/undo', { revision }),
        transfer: (date: string, digest: string) => send<{ queued: number }>('POST', '/reconciliation/transfer', { date, digest }),
    };
}

export type CashApi = ReturnType<typeof cashApi>;

/** Настройки или операции изменились, пока страница была открыта. */
export const isConflict = (error: unknown): boolean => error instanceof ApiError && error.status === 409;
