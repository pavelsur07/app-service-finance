import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { DealsWidget } from '@/react/modules/deals/features/deals-list/DealsWidget';
import type { DealsPageProps } from '@/react/modules/deals/features/deals-list/deals.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `deals-list` на странице «Сделки» (templates/deals/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="deals-list"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as DealsPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Сделки">
                <DealsWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
