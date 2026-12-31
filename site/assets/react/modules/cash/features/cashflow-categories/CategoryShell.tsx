import { CategoryShell as Shell } from '@/react/shared/category-tree/CategoryShell';
import type { CategoryShellProps } from '@/react/shared/category-tree/CategoryShell';
import { ROUTES } from './cashflowCategories.api';

/** Шапка страниц раздела «Категории ДДС», кроме списка. */
export function CategoryShell(props: Omit<CategoryShellProps, 'list'>): JSX.Element {
    return <Shell {...props} list={{ href: ROUTES.index, label: 'Категории ДДС' }} />;
}
