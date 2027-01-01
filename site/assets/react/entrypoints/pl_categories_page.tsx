import '@/styles/components/category-tree.css';
import { CategoryPages } from '@/react/modules/finance/features/pl-categories/CategoryPages';
import type { PlCategoriesPageProps } from '@/react/modules/finance/features/pl-categories/plCategories.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `pl-categories` — раздел «Категории ОПиУ» (templates/pl_category/page.html.twig): страница — `data-page`. Только монтирование. */
mountIsland<PlCategoriesPageProps>('pl-categories', 'Категории ОПиУ', (props, page) => (
    page === undefined ? null : <CategoryPages page={page} props={props} />
));
