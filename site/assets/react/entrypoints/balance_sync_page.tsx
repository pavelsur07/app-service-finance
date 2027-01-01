import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { SyncWidget } from '@/react/modules/balance/features/sync/SyncWidget';
import type { SyncPageProps } from '@/react/modules/balance/features/sync/SyncWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-sync` на странице «Синхронизация» (templates/balance/sync.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-sync"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as SyncPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Синхронизация">
                <SyncWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
