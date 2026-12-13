import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@/styles/pages/partners.css';
import { PartnerCash } from '@/react/modules/cash/features/partner/PartnerCash';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="partner-cash"]');
    if (!element || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="ДДС клиента">
                <PartnerCash />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
