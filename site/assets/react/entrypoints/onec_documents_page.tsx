import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { DocumentsWidget } from '@/react/modules/onec/features/documents/DocumentsWidget';
import type { DocumentsPageProps } from '@/react/modules/onec/features/documents/documents.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `onec-documents` на странице «Документы 1С» (templates/onec/data.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="onec-documents"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as DocumentsPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Документы 1С">
                <DocumentsWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
