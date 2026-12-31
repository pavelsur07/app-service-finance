import type { Category } from './plCategories.types';

/** Что произойдёт при удалении статьи. */
export function DeleteCategoryText({ item }: { item: Pick<Category, 'name' | 'code' | 'usedInFormulas'> }): JSX.Element {
    return (
        <>
            <p className="mb-0">«{item.name}» будет удалена без возможности восстановления. Её суммы в отчёте перейдут в «Без категории».</p>
            {item.usedInFormulas.length > 0 && (
                <p className="vf-cat-warn mt-3 mb-0">
                    Код {item.code} используется в формулах: {item.usedInFormulas.map((name) => `«${name}»`).join(', ')}. После удаления там появится неизвестный код.
                </p>
            )}
        </>
    );
}
