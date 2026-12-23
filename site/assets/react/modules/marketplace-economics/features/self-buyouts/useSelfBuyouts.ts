import { useCallback, useEffect, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { listSearch, readListState } from './selfBuyouts';
import type { ListState } from './selfBuyouts';
import type { SaveItem, SelfBuyoutListing, SelfBuyoutPage, SelfBuyoutPreview, SelfBuyoutsPageProps } from './self-buyouts.types';

const PER_PAGE = 50;

export interface SelfBuyoutsState {
    state: ListState;
    /** Период списка: из адреса или по умолчанию. */
    period: { from: string; to: string };
    page: SelfBuyoutPage | null;
    loading: boolean;
    error: string | null;
    setPeriod: (from: string, to: string) => void;
    setPage: (page: number) => void;
    hrefForPage: (page: number) => string;
    reload: () => void;
    /** Поиск товара для формы (сервер, ≤ 20). */
    searchListings: (query: string, signal: AbortSignal) => Promise<SelfBuyoutListing[]>;
    /** Записать пакет и перечитать список; ошибка — `ApiError` с текстом для пользователя. */
    save: (items: SaveItem[]) => Promise<void>;
    remove: (id: string) => Promise<void>;
    /** Разобрать файл: ничего не пишет. */
    preview: (file: File) => Promise<SelfBuyoutPreview>;
}

/** Отметки самовыкупа: период и страница — в адресе, данные и запись — через API модуля. */
export function useSelfBuyouts({ defaultFrom, defaultTo, csrfToken, routes }: SelfBuyoutsPageProps): SelfBuyoutsState {
    const { state, navigate, hrefFor } = useUrlState(readListState, listSearch);
    const [page, setPageData] = useState<SelfBuyoutPage | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [reloadKey, setReloadKey] = useState(0);
    const period = { from: state.from || defaultFrom, to: state.to || defaultTo };
    const query = new URLSearchParams({ from: period.from, to: period.to, page: String(state.page), limit: String(PER_PAGE) }).toString();

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        apiFetch<SelfBuyoutPage>(`${routes.list}?${query}`, { signal: controller.signal }).then(
            (data) => {
                setPageData(data);
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                if (e instanceof ApiError && e.code === 'page_out_of_range' && state.page > 1) {
                    navigate({ ...state, page: 1 }, true);

                    return;
                }
                setPageData(null);
                setError(e instanceof ApiError ? e.message : 'Не удалось загрузить отметки.');
                setLoading(false);
            },
        );

        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- `query` несёт всё состояние запроса
    }, [routes.list, query, reloadKey]);

    const reload = useCallback((): void => setReloadKey((key) => key + 1), []);
    const searchListings = useCallback(
        (q: string, signal: AbortSignal): Promise<SelfBuyoutListing[]> =>
            apiFetch<{ items: SelfBuyoutListing[] }>(`${routes.listings}?${new URLSearchParams({ q }).toString()}`, { signal }).then((data) => data.items ?? []),
        [routes.listings],
    );

    return {
        state,
        period,
        page,
        loading,
        error,
        setPeriod: (from, to) => navigate({ from, to, page: 1 }),
        setPage: (target) => navigate({ ...state, page: target }),
        hrefForPage: (target) => hrefFor({ ...state, page: target }),
        reload,
        searchListings,
        save: async (items) => {
            await apiFetch(routes.list, { method: 'POST', body: { items }, csrfToken });
            reload();
        },
        remove: async (id) => {
            await apiFetch(`${routes.list}/${encodeURIComponent(id)}`, { method: 'DELETE', csrfToken });
            reload();
        },
        preview: (file) => {
            const body = new FormData();
            body.append('file', file);

            return apiFetch<SelfBuyoutPreview>(routes.import, { method: 'POST', body, csrfToken });
        },
    };
}
