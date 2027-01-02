import '@/styles/pages/cash.css';
import type { AccountBalancesPageProps } from '@/react/modules/cash/features/account-balances/accountBalances.types';
import { AccountBalancesWidget } from '@/react/modules/cash/features/account-balances/AccountBalancesWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `account-balances` на странице «Остатки и счета» (templates/report/account_balances_structured.html.twig). Только монтирование. */
mountIsland<AccountBalancesPageProps>('account-balances', 'Остатки и счета', (props) => (
    <AccountBalancesWidget {...props} />
));
