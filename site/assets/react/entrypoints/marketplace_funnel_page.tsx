import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { FunnelWidget } from '@/react/modules/marketplace-funnel/features/funnel/FunnelWidget';
import type { FunnelPageProps } from '@/react/modules/marketplace-funnel/features/funnel/funnel.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `marketplace-funnel` на странице «Воронка продаж» (templates/marketplace_funnel/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="marketplace-funnel"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as FunnelPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Воронка продаж">
                <FunnelWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
