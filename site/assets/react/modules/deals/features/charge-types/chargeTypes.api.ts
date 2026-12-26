import { apiFetch } from '@/api/client';

export const LIST_URL = '/api/deals/charge-types';

/** Страницы Twig, на которые ведут ссылки острова. */
export const ROUTES = {
    new: '/deals/charge-types/new',
    edit: (id: string): string => `/deals/charge-types/${encodeURIComponent(id)}/edit`,
};

export function setChargeTypeActive(id: string, active: boolean, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}/active`, { method: 'POST', body: { active }, csrfToken });
}

export function setExpenseCategory(id: string, categoryId: string | null, previousCategoryId: string | null, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}/category`, { method: 'POST', body: { categoryId, previousCategoryId }, csrfToken });
}
