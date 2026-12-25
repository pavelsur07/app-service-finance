import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { ChargeTypesWidget } from '@/react/modules/deals/features/charge-types/ChargeTypesWidget';
import type { ChargeTypesPageProps } from '@/react/modules/deals/features/charge-types/chargeTypes.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `charge-types` на странице «Типы расходов» (templates/deals/charge_types/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="charge-types"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as ChargeTypesPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Типы расходов">
                <ChargeTypesWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
