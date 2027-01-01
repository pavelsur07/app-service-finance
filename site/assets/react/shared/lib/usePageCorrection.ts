import { useEffect } from 'react';
import { totalPages } from '@/react/shared/ui/pagination';
import type { Resource } from './useResource';
import type { UrlState } from './useUrlState';

interface Page {
    total: number;
    limit: number;
    /** Списки с items корректируем только при пустой выдаче. У групповой очереди есть лишь счётчики страниц. */
    items?: readonly unknown[];
}

export function correctedPage(page: number, current: Page | null): number | null {
    if (!current || current.total <= 0 || current.items?.length) return null;

    const last = totalPages(current.total, current.limit);
    return page > last ? last : null;
}

/** При удалении последних строк заменяем запись истории, сохраняя отбор и вкладку. */
export function usePageCorrection<T extends { page: number }>(
    { state, navigate }: UrlState<T>,
    { currentData }: Resource<Page>,
): void {
    const page = correctedPage(state.page, currentData);
    useEffect(() => {
        if (page !== null) navigate({ ...state, page }, true);
    }, [state, navigate, page]);
}
