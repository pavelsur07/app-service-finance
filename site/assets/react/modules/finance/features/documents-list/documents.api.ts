import { apiFetch } from '@/api/client';
import type { DocumentsPage, Tab } from './documents.types';

const BASE = '/api/finance/documents';
const PATHS: Record<Tab, string> = { index: BASE, operations: `${BASE}/operations`, deleted: `${BASE}/deleted` };

export function fetchDocuments(tab: Tab, search: string, signal: AbortSignal): Promise<DocumentsPage> {
    return apiFetch<DocumentsPage>(`${PATHS[tab]}${search}`, { signal });
}

export function mutateDocument(id: string, restore: boolean, csrfToken: string): Promise<void> {
    const path = `${BASE}/${encodeURIComponent(id)}`;

    return apiFetch<void>(restore ? `${path}/restore` : path, { method: restore ? 'POST' : 'DELETE', csrfToken });
}
