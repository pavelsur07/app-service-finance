import { EmptyState } from '@/react/shared/ui/EmptyState';
import type { ReactNode } from 'react';
import { Pagination } from '@/react/shared/ui/Pagination';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import type { PagedList } from './usePagedList';

export interface PagedTableProps<T> {
    list: PagedList<T>;
    resetHref?: string;
    /** «Загружаю историю» — для экранного диктора. */
    loadingLabel: string;
    empty: string;
    head: (data: T) => ReactNode;
    rows: (data: T) => ReactNode;
}

/** Таблица вкладки: загрузка, ошибка, пустота, строки и страницы. */
export function PagedTable<T extends { items: readonly unknown[]; total: number; limit: number }>({ list, loadingLabel, empty, head, rows, resetHref }: PagedTableProps<T>): JSX.Element {
    return (
        <LoadState resource={list.resource} skeleton={<BlockSkeleton label={loadingLabel} lines={6} />} resetHref={resetHref ?? list.hrefFor(1)} notFound={{ href: resetHref ?? list.hrefFor(1), label: 'К списку' }} inCard>
            {(data) => data.total === 0 ? (
                <EmptyState title={empty} />
            ) : (
                <>
                    {/* position-relative: иначе скрытая подпись колонки действий выходит из прокрутки и растягивает страницу на телефоне. */}
                    <div className="table-responsive position-relative">
                        <table className="table card-table vf-ops-table vf-cx-log">
                            <thead>{head(data)}</thead>
                            <tbody>{rows(data)}</tbody>
                        </table>
                    </div>
                    <div className="card-footer d-flex align-items-center">
                        <Pagination page={list.page} perPage={data.limit} total={data.total} hrefFor={list.hrefFor} onPage={list.setPage} />
                    </div>
                </>
            )}
        </LoadState>
    );
}
