import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { isSearch } from './tree';
import type { TreeItem, TreeRow } from './tree';
import type { CategoryTree, CategoryTreeView } from './useCategoryTree';

/** Уведомление, ошибка загрузки и сама загрузка — над таблицей. */
export function CategoryTreeStatus<T extends TreeItem>({ tree }: { tree: CategoryTree<T> }): JSX.Element {
    return (
        <>
            {tree.notice !== null && (
                <div className={`alert alert-${tree.notice.variant} alert-dismissible mb-3`} role={tree.notice.variant === 'danger' ? 'alert' : 'status'}>
                    <span>{tree.notice.text}</span>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={tree.closeNotice} />
                </div>
            )}

            {tree.error !== null && (
                <div className="alert alert-danger d-flex align-items-center gap-2" role="alert">
                    {tree.denied
                        ? <span>{tree.error}</span>
                        : <span><strong>Не удалось загрузить статьи.</strong> Проверьте связь и попробуйте ещё раз.</span>}
                    {!tree.denied && <button type="button" className="btn btn-sm ms-auto" onClick={tree.reload}>Повторить</button>}
                </div>
            )}

            {!tree.loaded && tree.error === null && <div className="card vf-ops-empty" role="status">Загрузка…</div>}
        </>
    );
}

export interface CategoryTreeCardProps<T extends TreeItem> {
    tree: CategoryTreeView<T> & { busy: boolean };
    label: string;
    /** Пять колонок до меню действий: 3-я скрывается до 1280 px, 5-я — до 1024 px. */
    columns: readonly [string, string, string, string, string];
    total: string;
    legend: ReactNode;
    /** Таблица уже лежит внутри карточки страницы: своей рамки нет. */
    embedded?: boolean;
    renderRow: (row: TreeRow<T>, searching: boolean) => ReactNode;
}

/** Таблица-дерево с поиском и раскрытием. */
export function CategoryTreeCard<T extends TreeItem>({ tree, label, columns, total, legend, embedded = false, renderRow }: CategoryTreeCardProps<T>): JSX.Element {
    const searching = isSearch(tree.query);
    const allOpen = tree.hasBranches && tree.allOpen;

    return (
        <section className={cn('vf-cat', !embedded && 'card')} aria-label={label}>
            <div className="vf-cat-bar">
                <div className="input-icon vf-cat-search">
                    <span className="input-icon-addon"><i className="ti ti-search" aria-hidden="true" /></span>
                    <input
                        type="search"
                        className="form-control"
                        placeholder="Найти по названию или коду"
                        aria-label="Найти статью"
                        value={tree.query}
                        onChange={(e) => tree.setQuery(e.target.value)}
                    />
                </div>
                <button type="button" className="btn" disabled={searching || !tree.hasBranches} onClick={tree.toggleAll}>
                    <i className={`ti ${allOpen ? 'ti-chevrons-up' : 'ti-chevrons-down'} me-1`} aria-hidden="true" />
                    {allOpen ? 'Свернуть все' : 'Развернуть все'}
                </button>
                <span className="vf-cat-total" role="status">{searching ? `Найдено: ${tree.rows.filter((row) => row.hit).length}` : total}</span>
            </div>
            {tree.rows.length > 0 && (
                <div
                    className="table-responsive"
                    aria-busy={tree.busy}
                    // Пока список меняется, строки недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                    ref={(el) => el?.toggleAttribute('inert', tree.busy)}
                >
                    <table className="table card-table table-vcenter vf-cat-table">
                        <thead>
                            <tr>
                                {columns.map((column) => <th key={column}>{column}</th>)}
                                <th className="vf-cat-act"><span className="visually-hidden">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>{tree.rows.map((row) => renderRow(row, searching))}</tbody>
                    </table>
                </div>
            )}
            {tree.rows.length === 0 && (
                <div className="vf-cat-none">Ничего не найдено. <button type="button" className="btn btn-link p-0" onClick={() => tree.setQuery('')}>Сбросить поиск</button></div>
            )}
            <div className="vf-cat-legend">{legend}</div>
        </section>
    );
}
