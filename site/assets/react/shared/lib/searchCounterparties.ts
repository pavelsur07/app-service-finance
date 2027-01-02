import { apiFetch } from '@/api/client';
import type { PickerItem, PickerSearch } from '@/react/shared/filters/ListPicker';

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

// CounterpartySearchQuery ограничивает выдачу двадцатью записями.
export const counterpartySearch: PickerSearch = {
    placeholder: 'Название или ИНН',
    ariaLabel: 'Найти контрагента по названию или ИНН',
    emptyText: 'Контрагент не найден. Проверьте название или ИНН.',
    hint: 'Введите от двух символов',
    limit: 20,
    load: searchCounterparties,
    async loadRecent(ids, signal) {
        const labels = await apiFetch<Record<string, string>>(
            '/api/counterparties/search?' + new URLSearchParams({ ids: ids.join(',') }),
            { signal },
        );
        return ids.flatMap((id) => typeof labels[id] === 'string' ? [{ id, label: labels[id] }] : []);
    },
};
