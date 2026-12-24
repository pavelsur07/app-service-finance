import { apiFetch } from '@/api/client';
import type { MoveDirection } from '@/react/shared/category-tree/useCategoryTree';

export const LIST_URL = '/api/finance/pl-categories';

/** Страницы Twig, на которые ведут ссылки острова. */
export const ROUTES = {
    new: '/pl-categories/new',
    newChild: (parentId: string): string => `/pl-categories/new?parent=${encodeURIComponent(parentId)}`,
    edit: (id: string): string => `/pl-categories/${encodeURIComponent(id)}/edit`,
    import: '/pl-categories/import',
    importTemplate: '/pl-categories/import?source=template',
    export: '/pl-categories/export/json',
};

export function moveCategory(id: string, direction: MoveDirection, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}/move`, { method: 'POST', body: { direction }, csrfToken });
}

export function deleteCategory(id: string, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}`, { method: 'DELETE', csrfToken });
}
