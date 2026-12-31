import { apiFetch } from '@/api/client';
import type { MoveDirection } from '@/react/shared/category-tree/useCategoryTree';
import type { FormRequest, ImportApplyRequest, ImportPreview, MarketplacePlan } from './plCategories.types';

export const LIST_URL = '/api/finance/pl-categories';

const IMPORT = `${LIST_URL}/import`;

export const API_URLS = {
    form: (parent: string): string => `${LIST_URL}/form${parent === '' ? '' : `?parent=${encodeURIComponent(parent)}`}`,
    card: (id: string): string => `${LIST_URL}/${encodeURIComponent(id)}`,
    import: IMPORT,
    previewTemplate: `${IMPORT}/preview?source=template`,
    previewCompany: (id: string): string => `${IMPORT}/preview?source=company&sourceCompanyId=${encodeURIComponent(id)}`,
    marketplace: `${IMPORT}/marketplace`,
    mapping: `${IMPORT}/template-mapping`,
};

/** Страницы раздела. */
export const ROUTES = {
    index: '/pl-categories/',
    new: '/pl-categories/new',
    newChild: (parentId: string): string => `/pl-categories/new?parent=${encodeURIComponent(parentId)}`,
    edit: (id: string): string => `/pl-categories/${encodeURIComponent(id)}/edit`,
    import: '/pl-categories/import',
    importTemplate: '/pl-categories/import?source=template',
    importMarketplace: '/pl-categories/import?source=marketplace',
    mapping: '/pl-categories/import/template-mapping',
    export: '/pl-categories/export/json',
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

export function previewFile(file: File, csrfToken: string): Promise<ImportPreview> {
    const body = new FormData();
    body.append('import_file', file);

    return apiFetch(`${IMPORT}/preview`, { method: 'POST', body, csrfToken });
}

export function applyImport(body: ImportApplyRequest, csrfToken: string): Promise<{ created: number; updated: number; unresolvedFormulaCodes: string[] }> {
    return apiFetch(`${IMPORT}/apply`, { method: 'POST', body, csrfToken });
}

export function applyMarketplace(csrfToken: string): Promise<MarketplacePlan> {
    return apiFetch(API_URLS.marketplace, { method: 'POST', csrfToken });
}

export function saveMapping(map: Record<string, string>, csrfToken: string): Promise<{ bound: number }> {
    return apiFetch(API_URLS.mapping, { method: 'POST', body: { map }, csrfToken });
}
