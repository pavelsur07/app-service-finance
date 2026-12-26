import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { ConnectionWidget } from '@/react/modules/onec/features/connection/ConnectionWidget';
import type { ConnectionPageProps } from '@/react/modules/onec/features/connection/connection.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `onec-connection` на странице «Подключение 1С» (templates/onec/card.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="onec-connection"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as ConnectionPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Подключение 1С">
                <ConnectionWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
