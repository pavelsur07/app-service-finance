import '@/styles/components/category-tree.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { CategoryPages } from '@/react/modules/finance/features/pl-categories/CategoryPages';
import type { PlCategoriesPageProps } from '@/react/modules/finance/features/pl-categories/plCategories.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `pl-categories` — раздел «Категории ОПиУ» (templates/pl_category/page.html.twig): страница — `data-page`. Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="pl-categories"]');
    const raw = element?.dataset.props;
    const page = element?.dataset.page;
    if (!element || raw === undefined || page === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as PlCategoriesPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Категории ОПиУ">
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
