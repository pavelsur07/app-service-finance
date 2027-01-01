import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { HistoryWidget } from '@/react/modules/balance/features/history/HistoryWidget';
import type { HistoryPageProps } from '@/react/modules/balance/features/history/HistoryWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-history` на странице «История изменений» (templates/balance/audit.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-history"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as HistoryPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="История изменений">
                <HistoryWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
