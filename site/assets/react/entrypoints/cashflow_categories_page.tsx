import '@/styles/components/category-tree.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { CashflowCategoriesWidget } from '@/react/modules/cash/features/cashflow-categories/CashflowCategoriesWidget';
import type { CashflowCategoriesPageProps } from '@/react/modules/cash/features/cashflow-categories/cashflowCategories.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `cashflow-categories` на странице «Категории ДДС» (templates/cashflow_category/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cashflow-categories"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as CashflowCategoriesPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Категории ДДС">
                <CashflowCategoriesWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
