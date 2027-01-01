import '@/styles/components/category-tree.css';
import { AccountsWidget } from '@/react/modules/balance/features/accounts/AccountsWidget';
import type { AccountsPageProps } from '@/react/modules/balance/features/accounts/accounts.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-accounts` на странице «Счета учёта» (templates/balance/accounts.html.twig). Только монтирование. */
mountIsland<AccountsPageProps>('balance-accounts', 'Счета учёта', (props) => {
    const slots = {
        actions: document.querySelector<HTMLElement>('[data-accounts-actions]'),
        notice: document.querySelector<HTMLElement>('[data-accounts-notice]'),
    };

    return <AccountsWidget {...props} slots={slots} />;
});
