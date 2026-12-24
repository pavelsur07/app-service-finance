import { useEffect, useMemo, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { DeleteCategoryDialog } from './DeleteCategoryDialog';
import { PlCategoriesView } from './PlCategoriesView';
import { deleteCategory, LIST_URL, moveCategory } from './plCategories.api';
import type { Category, CategoryList, MoveDirection, Notice, PlCategoriesPageProps } from './plCategories.types';
import { defaultOpen, parentIds, visibleRows } from './tree';
import { useOpenBranches } from './useOpenBranches';

const readQuery = (search: string): string => new URLSearchParams(search).get('q') ?? '';
const toSearch = (query: string): string => (query === '' ? '' : `?${new URLSearchParams({ q: query }).toString()}`);

/** Остров «Категории ОПиУ»: поиск в адресе, раскрытие в браузере, после изменения список перечитывается. */
export function PlCategoriesWidget({ companyId, canWrite, csrfToken }: PlCategoriesPageProps): JSX.Element {
    const list = useResource<CategoryList>(LIST_URL);
    const { state: query, navigate } = useUrlState(readQuery, toSearch);
    const branches = useOpenBranches(companyId);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [moving, setMoving] = useState(false);
    const [deleting, setDeleting] = useState<Category | null>(null);

    const items = useMemo(() => list.data?.items ?? [], [list.data]);
    const open = useMemo(() => new Set(branches.ids ?? defaultOpen(items)), [branches.ids, items]);
    const rows = useMemo(() => visibleRows(items, open, query), [items, open, query]);
    const parents = useMemo(() => parentIds(items), [items]);
    const allOpen = parents.every((id) => open.has(id));

    // Меню и окно закрыты, таблица на время запроса недоступна: после перечитывания фокус возвращается сам.
    const focusAfter = useRef<string | null>(null);
    useEffect(() => {
        if (list.data !== null && focusAfter.current !== null) {
            document.querySelector<HTMLElement>(focusAfter.current)?.focus();
            focusAfter.current = null;
        }
    }, [list.data]);

    const move = (item: Category, direction: MoveDirection): void => {
        setMoving(true);
        focusAfter.current = `[data-category="${item.id}"] .vf-pl-more`;
        setNotice(null);
        moveCategory(item.id, direction, csrfToken)
            .then(
                () => setNotice({ variant: 'success', text: `Статья «${item.name}» ${direction === 'up' ? 'поднята выше' : 'опущена ниже'}` }),
                (e: unknown) => setNotice({ variant: 'danger', text: e instanceof ApiError && e.status !== 0 ? e.message : 'Не удалось переместить статью. Попробуйте ещё раз.' }),
            )
            .finally(() => {
                setMoving(false);
                list.reload();
            });
    };

    return (
        <>
            <PlCategoriesView
                canWrite={canWrite}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                loaded={list.data !== null}
                busy={list.loading || moving}
                error={list.error}
                denied={list.denied}
                onRetry={list.reload}
                items={items}
                rows={rows}
                query={query}
                onQuery={(next) => navigate(next, true)}
                hasBranches={parents.length > 0}
                allOpen={allOpen}
                onToggleAll={() => branches.set(allOpen ? [] : parents)}
                onToggle={(id) => branches.set(open.has(id) ? [...open].filter((openId) => openId !== id) : [...open, id])}
                onMove={move}
                onDelete={(item) => {
                    setNotice(null);
                    setDeleting(item);
                }}
            />
            {deleting !== null && (
                <DeleteCategoryDialog
                    item={deleting}
                    onDelete={() => deleteCategory(deleting.id, csrfToken)
                        .then(() => {
                            focusAfter.current = '.vf-pl-search input';
                            setNotice({ variant: 'success', text: `Статья «${deleting.name}» удалена` });
                        })
                        // И при отказе: статью могли удалить или занять в другой вкладке.
                        .finally(list.reload)}
                    onClose={() => setDeleting(null)}
                />
            )}
        </>
    );
}
