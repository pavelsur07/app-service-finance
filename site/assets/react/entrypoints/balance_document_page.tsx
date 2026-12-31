import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { DocumentPage } from '@/react/modules/balance/features/document/DocumentPage';
import type { DocumentPageProps } from '@/react/modules/balance/features/document/document.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-document` на странице «Документ баланса» (templates/balance/document.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-document"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as DocumentPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Документ баланса">
                <DocumentPage {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
