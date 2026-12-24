import { apiFetch } from '@/api/client';
import type { MoveDirection } from '@/react/shared/category-tree/useCategoryTree';

export const LIST_URL = '/api/cash/cashflow-categories';

/** Страницы Twig, на которые ведут ссылки острова. */
export const ROUTES = {
    new: '/cashflow-categories/new',
    newChild: (parentId: string): string => `/cashflow-categories/new?parent=${encodeURIComponent(parentId)}`,
    edit: (id: string): string => `/cashflow-categories/${encodeURIComponent(id)}/edit`,
    import: '/cashflow-categories/import',
    export: '/cashflow-categories/export/json',
    groupChart: '/cashflow-categories/group-chart',
    transactions: (id: string): string => `/finance/cash-transactions/?categoryId=${encodeURIComponent(id)}`,
};

export function moveCategory(id: string, direction: MoveDirection, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}/move`, { method: 'POST', body: { direction }, csrfToken });
}

export function deleteCategory(id: string, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}`, { method: 'DELETE', csrfToken });
}
