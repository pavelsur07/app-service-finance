import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { TransactionsWidget } from '@/react/modules/cash/features/transactions-list/TransactionsWidget';
import type { TransactionsPageProps } from '@/react/modules/cash/features/transactions-list/transactions.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `cash-transactions` на странице «Операции ДДС» (templates/transaction/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cash-transactions"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as TransactionsPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Операции ДДС">
                <TransactionsWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
