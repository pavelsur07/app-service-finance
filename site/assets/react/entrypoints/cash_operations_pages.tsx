import '@/styles/pages/cash.css';
import { OperationsPages } from '@/react/modules/cash/features/operations-pages/OperationsPages';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cash-operations-pages`: вкладки «История», «Удалённые» и «Авто-правило применено»: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
mountIsland<unknown>('cash-operations-pages', 'Операции ДДС', (props, page) => (
    page === undefined ? null : <OperationsPages page={page} props={props} />
));
