import { CategoryShell as Shell } from '@/react/shared/category-tree/CategoryShell';
import type { CategoryShellProps } from '@/react/shared/category-tree/CategoryShell';
import { ROUTES } from './plCategories.api';

/** Шапка страниц раздела «Категории ОПиУ», кроме списка. */
export function CategoryShell(props: Omit<CategoryShellProps, 'list'>): JSX.Element {
    return <Shell {...props} list={{ href: ROUTES.index, label: 'Категории ОПиУ' }} />;
}
