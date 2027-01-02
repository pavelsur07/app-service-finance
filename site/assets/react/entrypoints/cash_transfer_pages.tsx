import '@/styles/pages/cash.css';
import { TransferPages } from '@/react/modules/cash/features/transfer/TransferPages';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cash-transfer-pages` — переводы между счетами: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
mountIsland<unknown>('cash-transfer-pages', 'Перевод между счетами', (props, page) => (
    page === undefined ? null : <TransferPages page={page} props={props} />
));
