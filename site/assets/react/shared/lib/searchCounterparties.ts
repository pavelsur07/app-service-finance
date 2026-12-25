import { apiFetch } from '@/api/client';
import type { PickerItem } from '@/react/shared/filters/ListPicker';

interface CounterpartyRow {
    id: string;
    name: string;
    displayName: string | null;
    inn: string | null;
}

/** Поиск контрагентов компании по названию или ИНН для `ListPicker`. */
export async function searchCounterparties(query: string, signal: AbortSignal): Promise<PickerItem[]> {
    const rows = await apiFetch<CounterpartyRow[]>(`/api/counterparties/search?q=${encodeURIComponent(query)}`, { signal });

    return rows.map((row) => ({ id: row.id, label: row.displayName || row.name, hint: row.inn ?? '' }));
}
