import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import type { AccountBalancesPageProps } from '@/react/modules/cash/features/account-balances/accountBalances.types';
import { AccountBalancesWidget } from '@/react/modules/cash/features/account-balances/AccountBalancesWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `account-balances` на странице «Остатки и счета» (templates/report/account_balances_structured.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="account-balances"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as AccountBalancesPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Остатки и счета">
                <AccountBalancesWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
