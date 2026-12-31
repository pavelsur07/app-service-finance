import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { CashWidget } from '@/react/modules/balance/features/cash/CashWidget';
import type { CashPageProps } from '@/react/modules/balance/features/cash/CashWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-cash` на странице «Проводки ДДС» (templates/balance/cash.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-cash"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as CashPageProps;
    const slots = {
        state: document.querySelector<HTMLElement>('[data-cash-state]'),
        notice: document.querySelector<HTMLElement>('[data-cash-notice]'),
    };

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Проводки ДДС">
                <CashWidget {...props} slots={slots} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
