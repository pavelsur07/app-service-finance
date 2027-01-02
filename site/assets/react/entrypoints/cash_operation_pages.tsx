import '@/styles/pages/cash.css';
import { OperationPages } from '@/react/modules/cash/features/operation/OperationPages';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cash-operation-pages` — страницы одной операции ДДС: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
mountIsland<unknown>('cash-operation-pages', 'Операция ДДС', (props, page) => (
    page === undefined ? null : <OperationPages page={page} props={props} />
));
