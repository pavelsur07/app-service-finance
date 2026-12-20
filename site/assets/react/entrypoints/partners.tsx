import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@/styles/pages/partners.css';
import { CabinetPage } from '@/react/modules/company/features/partners/CabinetPage';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="partners"]');
    if (!element || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Клиенты и доступы">
                <CabinetPage switchCsrf={element.dataset.switchCsrf ?? ''} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
