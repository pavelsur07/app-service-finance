import { apiFetch } from '@/api/client';
import type { Decision, Discrepancy, IssuedToken } from './connection.types';

export const ROUTES = {
    connections: '/onec/connections',
    documents: (connectionId: string): string => `/onec/connections/${connectionId}/data`,
    rawPart: (partId: string): string => `/onec/packages/${partId}/raw`,
};

export const cardUrl = (connectionId: string): string => `/api/onec/connections/${connectionId}`;

export interface ConnectionApi {
    auto: (org: string, kind: string, allowed: boolean) => Promise<void>;
    decide: (item: Discrepancy, decision: Decision) => Promise<void>;
    setExport: (organizationId: string, allowed: boolean) => Promise<void>;
    setLink: (bankAccountId: string, moneyAccountId: string | null) => Promise<void>;
    reissue: () => Promise<IssuedToken>;
    disable: () => Promise<void>;
}

/** Изменяющие запросы: токен `onec_api` в X-CSRF-Token. */
export function connectionApi(connectionId: string, csrfToken: string): ConnectionApi {
    const send = <T>(method: 'POST' | 'PUT', path: string, body?: unknown): Promise<T> => apiFetch<T>(`${cardUrl(connectionId)}${path}`, { method, body, csrfToken });

    return {
        auto: (org, kind, allowed) => send('PUT', `/organizations/${org}/auto/${kind}`, { allowed }),
        decide: (item, decision) => send('POST', `/movements/${item.organization_guid}/${item.guid}/${item.package_id}/${decision}`, { current_version: item.current_version }),
        setExport: (id, allowed) => send('PUT', `/organizations/${id}/export`, { allowed }),
        setLink: (id, moneyAccountId) => send('PUT', `/bank-accounts/${id}/link`, { money_account_id: moneyAccountId }),
        reissue: () => send('POST', '/token'),
        disable: () => send('POST', '/disable'),
    };
}
