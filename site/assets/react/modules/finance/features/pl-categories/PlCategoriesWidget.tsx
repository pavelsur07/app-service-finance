import { useState } from 'react';
import { useAudit } from './useAudit';
import { DeleteCategoryDialog } from '@/react/shared/category-tree/DeleteCategoryDialog';
import { useCategoryTree } from '@/react/shared/category-tree/useCategoryTree';
import { DeleteCategoryText } from './DeleteCategoryText';
import { PlCategoriesView } from './PlCategoriesView';
import { useNextNotice } from '@/react/shared/lib/nextNotice';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { deleteCategory, LIST_URL, moveCategory } from './plCategories.api';
import type { Category, PlCategoriesPageProps } from './plCategories.types';

/** Остров «Категории ОПиУ». */
export function PlCategoriesWidget({ companyId, canWrite, csrfToken }: Pick<PlCategoriesPageProps, 'companyId' | 'canWrite' | 'csrfToken'>): JSX.Element {
    const tree = useCategoryTree<Category>({
        listUrl: LIST_URL,
        storageKey: `vf.pl-categories.open.${companyId}`,
        moveItem: (id, direction) => moveCategory(id, direction, csrfToken),
        deleteItem: (id) => deleteCategory(id, csrfToken),
    });
    const item = tree.deleting;
    const audit = useAudit(csrfToken, tree.items);
    // Итог сохранения, импорта или удаления на прошлой странице.
    const [saved, setSaved] = useState(useNextNotice());

    return (
        <>
            <NoticeBar notice={saved === null ? null : { variant: 'success', text: saved }} onClose={() => setSaved(null)} />
            <PlCategoriesView audit={audit} canWrite={canWrite} tree={tree} />
            {item !== null && (
                <DeleteCategoryDialog
                    blocked={item.blockedReason === null ? null : `«${item.name}» используется: ${item.blockedReason}`}
                    exitLinks={item.exitLinks}
                    onDelete={() => tree.confirmDelete(item)}
                    onClose={tree.closeDelete}
                >
                    <DeleteCategoryText item={item} />
                </DeleteCategoryDialog>
            )}
        </>
    );
}
