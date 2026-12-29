import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { DocumentPages } from '@/react/modules/finance/features/document/DocumentPages';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `finance-document` — страницы одного документа ОПиУ: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="finance-document"]');
    const raw = element?.dataset.props;
    const page = element?.dataset.page;
    if (!element || raw === undefined || page === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Документ ОПиУ">
                <DocumentPages page={page} props={JSON.parse(raw)} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
