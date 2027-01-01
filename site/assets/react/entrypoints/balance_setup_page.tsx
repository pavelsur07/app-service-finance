import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { SetupWidget } from '@/react/modules/balance/features/setup/SetupWidget';
import type { SetupPageProps } from '@/react/modules/balance/features/setup/SetupWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-setup` на странице «Начало учёта» (templates/balance/setup.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-setup"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as SetupPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Начало учёта">
                <SetupWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
