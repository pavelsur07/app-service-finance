import { useEffect } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import type { Resource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { totalPages } from '@/react/shared/ui/pagination';
import { pageOf, pageParam, paramCodec } from '../auto-rules/common/params';

const pages = paramCodec(['page']);
const audit = paramCodec(['from', 'to', 'action', 'actor', 'q', 'transaction', 'page']);
type Filters = ReturnType<typeof audit.read>;

interface Page { items: readonly unknown[]; total: number; limit: number }

export interface PagedList<T> {
    resource: Resource<T>;
    page: number;
    hrefFor: (page: number) => string;
    setPage: (page: number) => void;
}

/** Список с номером страницы в адресе (`?page=`). */
export function usePagedList<T extends Page>(urlOf: ((page: number) => string) | string): PagedList<T> & { filters: Filters; apply: (next: Filters) => void } {
    const codec: typeof audit = typeof urlOf === 'string' ? audit : pages;
    const { state, navigate, hrefFor } = useUrlState(codec.read, codec.toSearch);
    const page = pageOf(state.page);
    const resource = useResource<T>(typeof urlOf === 'string' ? urlOf + codec.toSearch(state) : urlOf(page));
    const { data, loading } = resource;

    // Страница за концом списка (восстановили последние строки) — на последнюю непустую.
    useEffect(() => {
        if (!loading && data !== null && data.items.length === 0 && data.total > 0 && page > totalPages(data.total, data.limit)) {
            navigate({ ...state, page: pageParam(totalPages(data.total, data.limit)) }, true);
        }
    }, [data, loading, page, navigate, state]);

    return {
        filters: state,
        apply: (next) => navigate({ ...next, page: undefined }),
        resource,
        page,
        hrefFor: (next) => hrefFor({ ...state, page: pageParam(next) }),
        setPage: (next) => {
            navigate({ ...state, page: pageParam(next) });
            window.scrollTo({ top: 0 });
        },
    };
}
