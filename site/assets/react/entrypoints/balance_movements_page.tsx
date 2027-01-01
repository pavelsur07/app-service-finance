import { MovementsWidget } from '@/react/modules/balance/features/movements/MovementsWidget';
import type { MovementsPageProps } from '@/react/modules/balance/features/movements/movements.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-movements` на странице «Движения» (templates/balance/statement.html.twig). Только монтирование. */
mountIsland<MovementsPageProps>('balance-movements', 'Движения', (props) => (
    <MovementsWidget {...props} leadSlot={document.querySelector<HTMLElement>('[data-report-lead]')} />
));
