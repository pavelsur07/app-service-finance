import { useEffect } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { totalPages } from '@/react/shared/ui/pagination';
import { readFilters, toSearch } from './filters';
import type { Filters, ListState } from './filters';
import { transactionsUrl } from './transactions.api';
import type { TransactionPage } from './transactions.types';

export interface TransactionsState extends ListState {
    data: TransactionPage | null;
    loading: boolean;
    error: string | null;
    /** Адрес с неверным фильтром (400/422): повтор не поможет, поможет сброс. */
    invalidFilters: boolean;
    /** Новые фильтры — с первой страницы, запись в историю браузера. */
    setFilters: (filters: Filters) => void;
    setPage: (page: number) => void;
    /** Перечитать текущую страницу (после изменения). */
    reload: () => void;
    hrefFor: (filters: Filters, page?: number) => string;
}

const listSearch = ({ filters, page }: ListState): string => toSearch(filters, page);

/**
 * Состояние списка живёт в адресе (те же имена параметров, что у страницы): «Назад» и
 * «Вперёд» браузера возвращают фильтры и страницу.
 */
export function useTransactions(): TransactionsState {
    const { state, navigate, hrefFor } = useUrlState(readFilters, listSearch);
    const { data, loading, error, invalid, reload } = useResource<TransactionPage>(transactionsUrl(listSearch(state)));

    // Страница за концом списка (удалили последние строки) — на последнюю непустую. Один переход:
    // пока новая страница грузится, `data` ещё прежняя, но номер уже в пределах — условие ложно.
    useEffect(() => {
        if (!loading && data !== null && data.items.length === 0 && data.total > 0 && state.page > totalPages(data.total, data.limit)) {
            navigate({ filters: state.filters, page: totalPages(data.total, data.limit) }, true);
        }
    }, [data, loading, state, navigate]);

    return {
        ...state,
        data,
        loading,
        error: invalid ? 'В адресе страницы неверный фильтр.' : error,
        invalidFilters: invalid,
        setFilters: (filters) => navigate({ filters, page: 1 }),
        setPage: (page) => navigate({ filters: state.filters, page }),
        reload,
        hrefFor: (filters, page = 1) => hrefFor({ filters, page }),
    };
}
