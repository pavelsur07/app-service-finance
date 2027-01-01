import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { PeriodsWidget } from '@/react/modules/balance/features/periods/PeriodsWidget';
import type { PeriodsPageProps } from '@/react/modules/balance/features/periods/PeriodsWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-periods` на странице «Периоды» (templates/balance/periods.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-periods"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as PeriodsPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Периоды">
                <PeriodsWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
