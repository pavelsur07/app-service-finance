import { apiFetch } from '@/api/client';
import type { CounterpartyRequest } from './counterparties.types';

export const LIST_URL = '/api/counterparties';
export const NORMALIZE_URL = `${LIST_URL}/display-names/normalize`;
export const cardUrl = (id: string): string => `${LIST_URL}/${encodeURIComponent(id)}`;

/** Страницы раздела и соседних. */
export const ROUTES = {
    index: '/counterparties/',
    find: (query: string): string => `/counterparties/?q=${encodeURIComponent(query)}`,
    new: '/counterparties/new',
    edit: (id: string): string => `/counterparties/${encodeURIComponent(id)}/edit`,
    normalize: '/counterparties/display-names/normalize',
    settlements: (id: string): string => `/settlements/counterparties/${encodeURIComponent(id)}`,
    statementImport: '/cash/import/bank1c',
};

export function createCounterparty(body: CounterpartyRequest, csrfToken: string): Promise<{ id: string }> {
    return apiFetch(LIST_URL, { method: 'POST', body, csrfToken });
}

export function updateCounterparty(id: string, body: CounterpartyRequest, csrfToken: string): Promise<{ id: string }> {
    return apiFetch(cardUrl(id), { method: 'PUT', body, csrfToken });
}

export function setArchived(id: string, archived: boolean, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${cardUrl(id)}/${archived ? 'archive' : 'unarchive'}`, { method: 'POST', csrfToken });
}

export function applyName(id: string, csrfToken: string): Promise<{ name: string }> {
    return apiFetch(`${cardUrl(id)}/display-name`, { method: 'POST', csrfToken });
}

export function resetName(id: string, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${cardUrl(id)}/display-name`, { method: 'DELETE', csrfToken });
}

export function normalizeNames(csrfToken: string): Promise<{ changed: number; skippedConcurrent: number }> {
    return apiFetch(NORMALIZE_URL, { method: 'POST', csrfToken });
}
