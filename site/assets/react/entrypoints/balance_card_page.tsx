import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { CardWidget } from '@/react/modules/balance/features/card/CardWidget';
import type { CardPageProps } from '@/react/modules/balance/features/card/card.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-card` на карточке счёта и статьи (templates/balance/card.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-card"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as CardPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Карточка">
                <CardWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
