import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { TargetWidget } from '@/react/modules/balance/features/target/TargetWidget';
import type { TargetPageProps } from '@/react/modules/balance/features/target/TargetWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-target` на странице «Установить остаток» (templates/balance/target.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-target"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as TargetPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Установить остаток">
                <TargetWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
