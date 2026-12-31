import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type AccountRequest = components['schemas']['BalanceAccountFormRequest'];

export const LIST_URL = '/api/balance/accounts';
const accountUrl = (id: string): string => `${LIST_URL}/${encodeURIComponent(id)}`;

/** Страницы раздела. */
export const ROUTES = {
    index: '/balance/accounts',
    card: (id: string): string => `/balance/accounts/${encodeURIComponent(id)}/card`,
    target: (id: string): string => `/balance/accounts/${encodeURIComponent(id)}/target`,
    history: (id: string): string => `/balance/history/account/${encodeURIComponent(id)}`,
    article: (id: string): string => `/balance/articles/${encodeURIComponent(id)}/card`,
};

/** `id: null` — новый счёт. */
export function saveAccount(id: string | null, body: AccountRequest, csrfToken: string): Promise<{ id: string }> {
    return id === null ? apiFetch(LIST_URL, { method: 'POST', body, csrfToken }) : apiFetch(accountUrl(id), { method: 'PUT', body, csrfToken });
}

export function setArchived(id: string, archived: boolean, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${accountUrl(id)}/${archived ? 'archive' : 'restore'}`, { method: 'POST', csrfToken });
}

export function deleteAccount(id: string, csrfToken: string): Promise<void> {
    return apiFetch<void>(accountUrl(id), { method: 'DELETE', csrfToken });
}

export function rebuildBalances(reason: string, csrfToken: string): Promise<{ accounts: number }> {
    return apiFetch(`${LIST_URL}/rebuild`, { method: 'POST', body: { reason }, csrfToken });
}
