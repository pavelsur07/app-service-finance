import { useEffect } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import type { Resource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { totalPages } from '@/react/shared/ui/pagination';
import { pageOf, pageParam, paramCodec } from '../auto-rules/common/params';

const codec = paramCodec(['page']);

interface Page { items: readonly unknown[]; total: number; limit: number }

export interface PagedList<T> {
    resource: Resource<T>;
    page: number;
    hrefFor: (page: number) => string;
    setPage: (page: number) => void;
}

/** Список с номером страницы в адресе (`?page=`). */
export function usePagedList<T extends Page>(urlOf: (page: number) => string): PagedList<T> {
    const { state, navigate, hrefFor } = useUrlState(codec.read, codec.toSearch);
    const page = pageOf(state.page);
    const resource = useResource<T>(urlOf(page));
    const { data, loading } = resource;

    // Страница за концом списка (восстановили последние строки) — на последнюю непустую.
    useEffect(() => {
        if (!loading && data !== null && data.items.length === 0 && data.total > 0 && page > totalPages(data.total, data.limit)) {
            navigate({ page: pageParam(totalPages(data.total, data.limit)) }, true);
        }
    }, [data, loading, page, navigate]);

    return {
        resource,
        page,
        hrefFor: (next) => hrefFor({ page: pageParam(next) }),
        setPage: (next) => {
            navigate({ page: pageParam(next) });
            window.scrollTo({ top: 0 });
        },
    };
}
