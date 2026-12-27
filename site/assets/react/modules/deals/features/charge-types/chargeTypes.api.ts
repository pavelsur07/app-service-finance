import { apiFetch } from '@/api/client';

export const LIST_URL = '/api/deals/charge-types';

/** Страницы, на которые ведут ссылки острова. */
export const ROUTES = {
    new: '/deals/charge-types/new',
    edit: (id: string): string => `/deals/charge-types/${encodeURIComponent(id)}/edit`,
};

export function setChargeTypeActive(id: string, active: boolean, csrfToken: string, signal: AbortSignal): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}/active`, {
        method: 'POST',
        body: { active },
        csrfToken,
        signal,
    });
}
