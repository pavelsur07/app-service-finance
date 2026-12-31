import '@/styles/components/category-tree.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { AccountsWidget } from '@/react/modules/balance/features/accounts/AccountsWidget';
import type { AccountsPageProps } from '@/react/modules/balance/features/accounts/accounts.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-accounts` на странице «Счета учёта» (templates/balance/accounts.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-accounts"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as AccountsPageProps;
    const slots = {
        actions: document.querySelector<HTMLElement>('[data-accounts-actions]'),
        notice: document.querySelector<HTMLElement>('[data-accounts-notice]'),
    };

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Счета учёта">
                <AccountsWidget {...props} slots={slots} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
