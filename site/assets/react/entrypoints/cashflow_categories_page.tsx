import '@/styles/components/category-tree.css';
import { CategoryPages } from '@/react/modules/cash/features/cashflow-categories/CategoryPages';
import type { CashflowCategoriesPageProps } from '@/react/modules/cash/features/cashflow-categories/cashflowCategories.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cashflow-categories` — раздел «Категории ДДС» (templates/cashflow_category/page.html.twig): страница — `data-page`. Только монтирование. */
mountIsland<CashflowCategoriesPageProps>('cashflow-categories', 'Категории ДДС', (props, page) => (
    page === undefined ? null : <CategoryPages page={page} props={props} />
));
