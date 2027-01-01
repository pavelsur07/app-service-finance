import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { AccessWidget } from '@/react/modules/balance/features/access/AccessWidget';
import type { AccessPageProps } from '@/react/modules/balance/features/access/AccessWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-access` на странице «Права доступа» (templates/balance/access.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-access"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as AccessPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Права доступа">
                <AccessWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
