import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { MovementsWidget } from '@/react/modules/balance/features/movements/MovementsWidget';
import type { MovementsPageProps } from '@/react/modules/balance/features/movements/movements.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-movements` на странице «Движения» (templates/balance/statement.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-movements"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as MovementsPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Движения">
                <MovementsWidget {...props} leadSlot={document.querySelector<HTMLElement>('[data-report-lead]')} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
