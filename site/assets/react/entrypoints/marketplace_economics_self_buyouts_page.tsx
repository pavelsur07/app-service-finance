import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@/styles/pages/marketplace-economics.css';
import { SelfBuyoutsWidget } from '@/react/modules/marketplace-economics/features/self-buyouts/SelfBuyoutsWidget';
import type { SelfBuyoutsPageProps } from '@/react/modules/marketplace-economics/features/self-buyouts/self-buyouts.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `marketplace-economics-self-buyouts` (templates/marketplace_economics/self_buyouts.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="marketplace-economics-self-buyouts"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as SelfBuyoutsPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Самовыкупы">
                <SelfBuyoutsWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
