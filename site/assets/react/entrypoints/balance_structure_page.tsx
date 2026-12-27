import '@/styles/components/category-tree.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BalanceStructureWidget } from '@/react/modules/balance/features/structure/BalanceStructureWidget';
import type { BalanceStructurePageProps } from '@/react/modules/balance/features/structure/structure.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-structure` на странице «Статьи баланса» (templates/balance_structure/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-structure"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as BalanceStructurePageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Статьи баланса">
                <BalanceStructureWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
