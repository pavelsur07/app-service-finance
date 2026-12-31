import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { CounterpartyPages } from '@/react/modules/company/features/counterparties/CounterpartyPages';
import type { CounterpartiesPageProps } from '@/react/modules/company/features/counterparties/counterparties.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `counterparties` — раздел «Контрагенты» (templates/counterparty/page.html.twig): страница — `data-page`. Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="counterparties"]');
    const raw = element?.dataset.props;
    const page = element?.dataset.page;
    if (!element || raw === undefined || page === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as CounterpartiesPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Контрагенты">
                <CounterpartyPages page={page} props={props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
