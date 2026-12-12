import { useCallback, useEffect, useMemo, useState } from 'react';
import { ApiError } from '@/api/client';
import { totalPages } from '@/react/shared/ui/pagination';
import { readFilters, toSearch } from './filters';
import type { Filters, ListState } from './filters';
import { fetchTransactions } from './transactions.api';
import type { TransactionPage } from './transactions.types';

export interface TransactionsState extends ListState {
    data: TransactionPage | null;
    loading: boolean;
    error: string | null;
    /** Адрес с неверным фильтром (422): повтор не поможет, поможет сброс. */
    invalidFilters: boolean;
    /** Новые фильтры — с первой страницы, запись в историю браузера. */
    setFilters: (filters: Filters) => void;
    setPage: (page: number) => void;
    /** Перечитать текущую страницу (после изменения). */
    reload: () => void;
    hrefFor: (filters: Filters, page?: number) => string;
}

const readLocation = (): ListState => readFilters(window.location.search);

/**
 * Состояние списка живёт в адресе (те же имена параметров, что у страницы): «Назад» и
 * «Вперёд» браузера возвращают фильтры и страницу. Ответ устаревшего запроса отбрасывается.
 */
export function useTransactions(): TransactionsState {
    const [state, setState] = useState<ListState>(readLocation);
    const [data, setData] = useState<TransactionPage | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<{ text: string; invalidFilters: boolean } | null>(null);
    const [reloadKey, setReloadKey] = useState(0);
    const search = toSearch(state.filters, state.page);

    useEffect(() => {
        const onPop = (): void => setState(readLocation());
        window.addEventListener('popstate', onPop);

        return () => window.removeEventListener('popstate', onPop);
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        fetchTransactions(search, controller.signal).then(
            (page) => {
                setData(page);
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                // Список под ошибкой не показываем: он от прежних фильтров.
                setData(null);
                const invalidFilters = e instanceof ApiError && e.status === 422;
                setError({
                    text: invalidFilters ? 'В адресе страницы неверный фильтр.' : e instanceof ApiError ? e.message : 'Не удалось загрузить операции.',
                    invalidFilters,
                });
                setLoading(false);
            },
        );

        return () => controller.abort();
    }, [search, reloadKey]);

    const navigate = useCallback((next: ListState, replace = false): void => {
        const url = `${window.location.pathname}${toSearch(next.filters, next.page)}`;
        window.history[replace ? 'replaceState' : 'pushState'](null, '', url);
        setState(next);
    }, []);

    // Страница за концом списка (удалили последние строки) — на последнюю непустую. Один переход:
    // пока новая страница грузится, `data` ещё прежняя, но номер уже в пределах — условие ложно.
    useEffect(() => {
        if (!loading && data !== null && data.items.length === 0 && data.total > 0 && state.page > totalPages(data.total, data.limit)) {
            navigate({ filters: state.filters, page: totalPages(data.total, data.limit) }, true);
        }
    }, [data, loading, state, navigate]);

    return useMemo(() => ({
        ...state,
        data,
        loading,
        error: error?.text ?? null,
        invalidFilters: error?.invalidFilters ?? false,
        setFilters: (filters: Filters) => navigate({ filters, page: 1 }),
        setPage: (page: number) => navigate({ filters: state.filters, page }),
        reload: () => setReloadKey((k) => k + 1),
        hrefFor: (filters: Filters, page = 1) => `${window.location.pathname}${toSearch(filters, page)}`,
    }), [state, data, loading, error, navigate]);
}
