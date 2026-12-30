import { apiFetch } from '@/api/client';
import type { MoveDirection } from '@/react/shared/category-tree/useCategoryTree';
import type { FormRequest, ImportPreview } from './cashflowCategories.types';

export const LIST_URL = '/api/cash/cashflow-categories';

const GROUP_CHART = '/api/cash/cashflow-group-chart';

export const API_URLS = {
    form: (parent: string): string => `${LIST_URL}/form${parent === '' ? '' : `?parent=${encodeURIComponent(parent)}`}`,
    card: (id: string): string => `${LIST_URL}/${encodeURIComponent(id)}`,
    groupChart: GROUP_CHART,
};

/** Страницы раздела. */
export const ROUTES = {
    index: '/cashflow-categories/',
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

export function createCategory(body: FormRequest, csrfToken: string): Promise<{ id: string }> {
    return apiFetch(LIST_URL, { method: 'POST', body, csrfToken });
}

export function updateCategory(id: string, body: FormRequest, csrfToken: string): Promise<{ id: string }> {
    return apiFetch(API_URLS.card(id), { method: 'PUT', body, csrfToken });
}

export function previewImport(file: File, csrfToken: string): Promise<ImportPreview> {
    const body = new FormData();
    body.append('import_file', file);

    return apiFetch(`${LIST_URL}/import/preview`, { method: 'POST', body, csrfToken });
}

export function applyImport({ payload, newIds, fingerprint }: ImportPreview, csrfToken: string): Promise<{ created: number; updated: number }> {
    return apiFetch(`${LIST_URL}/import/apply`, { method: 'POST', body: { payload, newIds, fingerprint }, csrfToken });
}

export function applyGroupChart(csrfToken: string): Promise<{ bound: number; created: number; conflicts: number }> {
    return apiFetch(`${GROUP_CHART}/apply`, { method: 'POST', csrfToken });
}

export function bindGroupCode(id: string, code: string, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${API_URLS.card(id)}/group-code`, { method: 'POST', body: { code }, csrfToken });
}
