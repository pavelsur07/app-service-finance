import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { DealFormWidget } from '@/react/modules/deals/features/deal-form/DealFormWidget';
import type { DealFormProps } from '@/react/modules/deals/features/deal-form/DealFormWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `deal-form` на странице «Сделка» (templates/deals/form.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="deal-form"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as DealFormProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Сделка">
                <DealFormWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
