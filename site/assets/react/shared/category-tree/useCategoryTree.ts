import { useEffect, useMemo, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { defaultOpen, parentIds, visibleRows } from './tree';
import type { TreeItem, TreeRow } from './tree';
import { useOpenBranches } from './useOpenBranches';

export type MoveDirection = 'up' | 'down';

export interface Notice {
    variant: 'success' | 'danger';
    text: string;
}

export interface CategoryTreeOptions {
    listUrl: string;
    /** Ключ раскрытых веток в браузере. */
    storageKey: string;
    moveItem: (id: string, direction: MoveDirection) => Promise<void>;
    deleteItem: (id: string) => Promise<void>;
}

/** Состояние таблицы-дерева: то, что нужно `CategoryTreeCard` и странице вокруг неё. */
export interface CategoryTreeView<T extends TreeItem> {
    rows: readonly TreeRow<T>[];
    query: string;
    setQuery: (query: string) => void;
    /** Есть что раскрывать: хотя бы у одной статьи есть вложенные. */
    hasBranches: boolean;
    allOpen: boolean;
    toggleAll: () => void;
    toggle: (id: string) => void;
}

export interface CategoryTree<T extends TreeItem> extends CategoryTreeView<T> {
    notice: Notice | null;
    closeNotice: () => void;
    loaded: boolean;
    /** Список перечитывается или статья перемещается: таблица недоступна. */
    busy: boolean;
    error: string | null;
    denied: boolean;
    reload: () => void;
    items: readonly T[];
    move: (item: T, direction: MoveDirection) => void;
    /** Статья в окне удаления. */
    deleting: T | null;
    askDelete: (item: T) => void;
    closeDelete: () => void;
    confirmDelete: (item: T) => Promise<void>;
}

const readQuery = (search: string): string => new URLSearchParams(search).get('q') ?? '';
const toSearch = (query: string): string => (query === '' ? '' : `?${new URLSearchParams({ q: query }).toString()}`);

/** Поиск и раскрытие для серверных данных и списков из API. */
export function useCategoryTreeView<T extends TreeItem>(items: readonly T[], storageKey: string): CategoryTreeView<T> {
    const { state: query, navigate } = useUrlState(readQuery, toSearch);
    const branches = useOpenBranches(storageKey);
    const open = useMemo(() => new Set(branches.ids ?? defaultOpen(items)), [branches.ids, items]);
    const rows = useMemo(() => visibleRows(items, open, query), [items, open, query]);
    const parents = useMemo(() => parentIds(items), [items]);
    const allOpen = parents.every((id) => open.has(id));

    return {
        rows,
        query,
        setQuery: (next) => navigate(next, true),
        hasBranches: parents.length > 0,
        allOpen,
        toggleAll: () => branches.set(allOpen ? [] : parents),
        toggle: (id) => branches.set(open.has(id) ? [...open].filter((openId) => openId !== id) : [...open, id]),
    };
}

/** Справочник-дерево: поиск в адресе, раскрытие в браузере, после изменения список перечитывается. */
export function useCategoryTree<T extends TreeItem>({ listUrl, storageKey, moveItem, deleteItem }: CategoryTreeOptions): CategoryTree<T> {
    const list = useResource<{ items: T[] }>(listUrl);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [moving, setMoving] = useState(false);
    const [deleting, setDeleting] = useState<T | null>(null);

    const items = useMemo(() => list.data?.items ?? [], [list.data]);
    const view = useCategoryTreeView(items, storageKey);

    // Меню и окно закрыты, таблица на время запроса недоступна: после перечитывания фокус возвращается сам.
    const focusAfter = useRef<string | null>(null);
    useEffect(() => {
        if (list.data !== null && focusAfter.current !== null) {
            document.querySelector<HTMLElement>(focusAfter.current)?.focus();
            focusAfter.current = null;
        }
    }, [list.data]);

    return {
        notice,
        closeNotice: () => setNotice(null),
        loaded: list.data !== null,
        busy: list.loading || moving,
        error: list.error,
        denied: list.denied,
        reload: list.reload,
        items,
        ...view,
        move: (item, direction) => {
            setMoving(true);
            focusAfter.current = `[data-category="${item.id}"] .vf-cat-more`;
            setNotice(null);
            moveItem(item.id, direction)
                .then(
                    () => setNotice({ variant: 'success', text: `Статья «${item.name}» ${direction === 'up' ? 'поднята выше' : 'опущена ниже'}` }),
                    (e: unknown) => setNotice({ variant: 'danger', text: e instanceof ApiError && e.status !== 0 ? e.message : 'Не удалось переместить статью. Попробуйте ещё раз.' }),
                )
                .finally(() => {
                    setMoving(false);
                    list.reload();
                });
        },
        deleting,
        askDelete: (item) => {
            setNotice(null);
            setDeleting(item);
        },
        closeDelete: () => setDeleting(null),
        confirmDelete: (item) => deleteItem(item.id)
            .then(() => {
                focusAfter.current = '.vf-cat-search input';
                setNotice({ variant: 'success', text: `Статья «${item.name}» удалена` });
            })
            // И при отказе: статью могли удалить или занять в другой вкладке.
            .finally(list.reload),
    };
}
