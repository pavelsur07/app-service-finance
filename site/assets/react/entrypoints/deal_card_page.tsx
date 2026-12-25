import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import type { DealCardPageProps } from '@/react/modules/deals/features/deal-card/dealCard.types';
import { DealCardWidget } from '@/react/modules/deals/features/deal-card/DealCardWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `deal-card` на странице сделки (templates/deals/show.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="deal-card"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as DealCardPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Карточка сделки">
                <DealCardWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
