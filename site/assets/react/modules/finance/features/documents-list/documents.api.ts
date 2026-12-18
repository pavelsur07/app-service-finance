import { apiFetch } from '@/api/client';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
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

interface CounterpartyResponse { id: string; name: string; displayName: string | null; inn: string | null }

export async function searchCounterparties(query: string, signal: AbortSignal): Promise<PickerItem[]> {
    const rows = await apiFetch<CounterpartyResponse[]>(`/api/counterparties/search?q=${encodeURIComponent(query)}`, { signal });

    return rows.map((row) => ({ id: row.id, label: row.displayName || row.name, hint: row.inn ?? '' }));
}
