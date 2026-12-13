import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@/styles/pages/marketplace-economics.css';
import { SkuEconomicsWidget } from '@/react/modules/marketplace-economics/features/sku-economics/SkuEconomicsWidget';
import type { SkuEconomicsPageProps } from '@/react/modules/marketplace-economics/features/sku-economics/sku-economics.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `marketplace-economics-sku` на странице «Экономика SKU» (templates/marketplace_economics/sku.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="marketplace-economics-sku"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as SkuEconomicsPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Экономика SKU">
                <SkuEconomicsWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
