import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { ChargeTypeFormWidget } from '@/react/modules/deals/features/charge-type-form/ChargeTypeFormWidget';
import type { ChargeTypeFormProps } from '@/react/modules/deals/features/charge-type-form/ChargeTypeFormWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `charge-type-form` на странице «Тип расходов» (templates/deals/charge_types/form.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="charge-type-form"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as ChargeTypeFormProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Тип расходов">
                <ChargeTypeFormWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
