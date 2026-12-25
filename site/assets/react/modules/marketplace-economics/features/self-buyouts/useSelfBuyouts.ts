import { useCallback } from 'react';
import { apiFetch } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { listSearch, readListState } from './selfBuyouts';
import type { ListState } from './selfBuyouts';
import type { SaveItem, SelfBuyoutHint, SelfBuyoutListing, SelfBuyoutPage, SelfBuyoutPreview, SelfBuyoutSale, SelfBuyoutsPageProps } from './self-buyouts.types';

const PER_PAGE = 50;

/** Подсказки «похоже на самовыкуп» за период списка. */
export interface HintsState {
    items: SelfBuyoutHint[];
    /** Всего за период: `items` — не больше предела сервера. */
    total: number;
    loading: boolean;
    error: string | null;
    reload: () => void;
}

export interface SelfBuyoutsState {
    hints: HintsState;
    state: ListState;
    /** Период списка: из адреса или по умолчанию. */
    period: { from: string; to: string };
    page: SelfBuyoutPage | null;
    loading: boolean;
    error: string | null;
    /** Сервер отклонил параметры (400/422): повтор не поможет, поможет другой период. */
    invalid: boolean;
    setPeriod: (from: string, to: string) => void;
    setPage: (page: number) => void;
    hrefForPage: (page: number) => string;
    reload: () => void;
    /** Поиск товара для формы (сервер, ≤ 20). */
    searchListings: (query: string, signal: AbortSignal) => Promise<SelfBuyoutListing[]>;
    /** Продажи товара за день по ценам — выбор цены в форме. */
    loadSales: (listingId: string, date: string, signal: AbortSignal) => Promise<SelfBuyoutSale[]>;
    /** Записать пакет и перечитать список; ошибка — `ApiError` с текстом для пользователя. */
    save: (items: SaveItem[]) => Promise<void>;
    remove: (id: string) => Promise<void>;
    /** Разобрать файл: ничего не пишет. */
    preview: (file: File) => Promise<SelfBuyoutPreview>;
}

/** Отметки самовыкупа: период и страница — в адресе, данные и запись — через API модуля. */
export function useSelfBuyouts({ defaultFrom, defaultTo, csrfToken, routes }: SelfBuyoutsPageProps): SelfBuyoutsState {
    const { state, navigate, hrefFor } = useUrlState(readListState, listSearch);
    const period = { from: state.from || defaultFrom, to: state.to || defaultTo };
    const query = new URLSearchParams({ from: period.from, to: period.to, page: String(state.page), limit: String(PER_PAGE) }).toString();

    const { data, loading, error, invalid, reload } = useResource<SelfBuyoutPage>(`${routes.list}?${query}`, ({ code }) => {
        if (code !== 'page_out_of_range' || state.page === 1) {
            return false;
        }
        navigate({ ...state, page: 1 }, true);

        return true;
    });

    const hints = useResource<{ items: SelfBuyoutHint[]; total: number }>(`${routes.hints}?${new URLSearchParams(period).toString()}`);
    // отметка меняет и список, и подсказки
    const reloadAll = (): void => {
        reload();
        hints.reload();
    };

    const searchListings = useCallback(
        (q: string, signal: AbortSignal): Promise<SelfBuyoutListing[]> =>
            apiFetch<{ items: SelfBuyoutListing[] }>(`${routes.listings}?${new URLSearchParams({ q }).toString()}`, { signal }).then((found) => found.items ?? []),
        [routes.listings],
    );

    const loadSales = useCallback(
        (listingId: string, date: string, signal: AbortSignal): Promise<SelfBuyoutSale[]> =>
            apiFetch<{ items: SelfBuyoutSale[] }>(`${routes.sales}?${new URLSearchParams({ listing_id: listingId, date }).toString()}`, { signal }).then((found) => found.items),
        [routes.sales],
    );

    return {
        // неверный период объясняет список
        hints: { items: hints.data?.items ?? [], total: hints.data?.total ?? 0, loading: hints.loading, error: hints.invalid ? null : hints.error, reload: hints.reload },
        state,
        period,
        page: data,
        loading,
        error,
        invalid,
        setPeriod: (from, to) => navigate({ from, to, page: 1 }),
        setPage: (target) => navigate({ ...state, page: target }),
        hrefForPage: (target) => hrefFor({ ...state, page: target }),
        reload,
        searchListings,
        loadSales,
        save: async (items) => {
            await apiFetch(routes.list, { method: 'POST', body: { items }, csrfToken });
            reloadAll();
        },
        remove: async (id) => {
            await apiFetch(`${routes.list}/${encodeURIComponent(id)}`, { method: 'DELETE', csrfToken });
            reloadAll();
        },
        preview: (file) => {
            const body = new FormData();
            body.append('file', file);

            return apiFetch<SelfBuyoutPreview>(routes.import, { method: 'POST', body, csrfToken });
        },
    };
}
