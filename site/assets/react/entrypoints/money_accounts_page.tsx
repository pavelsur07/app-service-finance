import '@/styles/pages/cash.css';
import { mountIsland } from '@/react/shared/lib/mountIsland';
import { AccountsWidget } from '@/react/modules/cash/features/money-accounts/AccountsWidget';
import type { Props } from '@/react/modules/cash/features/money-accounts/accounts.api';

mountIsland<Props>('money-accounts', 'Счета и кассы', (props) => <AccountsWidget {...props} />);
