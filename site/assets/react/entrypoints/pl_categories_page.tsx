import '@/styles/components/category-tree.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { PlCategoriesWidget } from '@/react/modules/finance/features/pl-categories/PlCategoriesWidget';
import type { PlCategoriesPageProps } from '@/react/modules/finance/features/pl-categories/plCategories.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `pl-categories` на странице «Категории ОПиУ» (templates/pl_category/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="pl-categories"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as PlCategoriesPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Категории ОПиУ">
                <PlCategoriesWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
