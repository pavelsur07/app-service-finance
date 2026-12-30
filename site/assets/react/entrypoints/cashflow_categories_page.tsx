import '@/styles/components/category-tree.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { CategoryPages } from '@/react/modules/cash/features/cashflow-categories/CategoryPages';
import type { CashflowCategoriesPageProps } from '@/react/modules/cash/features/cashflow-categories/cashflowCategories.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `cashflow-categories` — раздел «Категории ДДС» (templates/cashflow_category/page.html.twig): страница — `data-page`. Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cashflow-categories"]');
    const raw = element?.dataset.props;
    const page = element?.dataset.page;
    if (!element || raw === undefined || page === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as CashflowCategoriesPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Категории ДДС">
                <CategoryPages page={page} props={props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
