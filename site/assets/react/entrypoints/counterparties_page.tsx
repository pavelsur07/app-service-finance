import { CounterpartyPages } from '@/react/modules/company/features/counterparties/CounterpartyPages';
import type { CounterpartiesPageProps } from '@/react/modules/company/features/counterparties/counterparties.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `counterparties` — раздел «Контрагенты» (templates/counterparty/page.html.twig): страница — `data-page`. Только монтирование. */
mountIsland<CounterpartiesPageProps>('counterparties', 'Контрагенты', (props, page) => (
    page === undefined ? null : <CounterpartyPages page={page} props={props} />
));
