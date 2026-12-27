import { useAudit } from './useAudit';
import { DeleteCategoryDialog } from '@/react/shared/category-tree/DeleteCategoryDialog';
import { useCategoryTree } from '@/react/shared/category-tree/useCategoryTree';
import { PlCategoriesView } from './PlCategoriesView';
import { deleteCategory, LIST_URL, moveCategory } from './plCategories.api';
import type { Category, PlCategoriesPageProps } from './plCategories.types';

/** Остров «Категории ОПиУ». */
export function PlCategoriesWidget({ companyId, canWrite, csrfToken }: PlCategoriesPageProps): JSX.Element {
    const tree = useCategoryTree<Category>({
        listUrl: LIST_URL,
        storageKey: `vf.pl-categories.open.${companyId}`,
        moveItem: (id, direction) => moveCategory(id, direction, csrfToken),
        deleteItem: (id) => deleteCategory(id, csrfToken),
    });
    const item = tree.deleting;
    const audit = useAudit(csrfToken, tree.items);

    return (
        <>
            <PlCategoriesView audit={audit} canWrite={canWrite} tree={tree} />
            {item !== null && (
                <DeleteCategoryDialog
                    blocked={item.blockedReason === null ? null : `«${item.name}» используется: ${item.blockedReason}`}
                    exitLinks={item.exitLinks}
                    onDelete={() => tree.confirmDelete(item)}
                    onClose={tree.closeDelete}
                >
                    <p className="mb-0">«{item.name}» будет удалена без возможности восстановления. Её суммы в отчёте перейдут в «Без категории».</p>
                    {item.usedInFormulas.length > 0 && (
                        <p className="vf-cat-warn mt-3 mb-0">
                            Код {item.code} используется в формулах: {item.usedInFormulas.map((name) => `«${name}»`).join(', ')}. После удаления там появится неизвестный код.
                        </p>
                    )}
                </DeleteCategoryDialog>
            )}
        </>
    );
}
