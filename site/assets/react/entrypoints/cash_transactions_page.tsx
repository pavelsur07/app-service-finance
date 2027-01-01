import { TransactionsWidget } from '@/react/modules/cash/features/transactions-list/TransactionsWidget';
import type { TransactionsPageProps } from '@/react/modules/cash/features/transactions-list/transactions.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cash-transactions` на странице «Операции ДДС» (templates/transaction/index.html.twig). Только монтирование. */
mountIsland<TransactionsPageProps>('cash-transactions', 'Операции ДДС', (props) => (
    <TransactionsWidget {...props} />
));
