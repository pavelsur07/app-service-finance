import { useState } from 'react';
import { DeleteCategoryDialog } from '@/react/shared/category-tree/DeleteCategoryDialog';
import { useCategoryTree } from '@/react/shared/category-tree/useCategoryTree';
import { useNextNotice } from '@/react/shared/lib/nextNotice';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { deleteCategory, LIST_URL, moveCategory, ROUTES } from './cashflowCategories.api';
import type { CashflowCategoriesPageProps, Category } from './cashflowCategories.types';
import { CashflowCategoriesView } from './CashflowCategoriesView';

/** Остров «Категории ДДС». */
export function CashflowCategoriesWidget({ companyId, canWrite, csrfToken }: CashflowCategoriesPageProps): JSX.Element {
    const tree = useCategoryTree<Category>({
        listUrl: LIST_URL,
        storageKey: `vf.cashflow-categories.open.${companyId}`,
        moveItem: (id, direction) => moveCategory(id, direction, csrfToken),
        deleteItem: (id) => deleteCategory(id, csrfToken),
    });
    const item = tree.deleting;
    // Итог сохранения, загрузки или удаления на прошлой странице.
    const [saved, setSaved] = useState(useNextNotice());

    return (
        <>
            <NoticeBar notice={saved === null ? null : { variant: 'success', text: saved }} onClose={() => setSaved(null)} />
            <CashflowCategoriesView canWrite={canWrite} tree={tree} />
            {item !== null && (
                <DeleteCategoryDialog
                    blocked={item.blockedReason === null ? null : `«${item.name}». ${item.blockedReason}`}
                    exitLinks={item.transactions > 0 ? [{ href: ROUTES.transactions(item.id), label: 'Операции со статьёй' }] : []}
                    onDelete={() => tree.confirmDelete(item)}
                    onClose={tree.closeDelete}
                >
                    <p className="mb-0">«{item.name}» будет удалена без возможности восстановления.</p>
                </DeleteCategoryDialog>
            )}
        </>
    );
}
