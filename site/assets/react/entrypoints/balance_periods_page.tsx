import { PeriodsWidget } from '@/react/modules/balance/features/periods/PeriodsWidget';
import type { PeriodsPageProps } from '@/react/modules/balance/features/periods/PeriodsWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-periods` на странице «Периоды» (templates/balance/periods.html.twig). Только монтирование. */
mountIsland<PeriodsPageProps>('balance-periods', 'Периоды', (props) => (
    <PeriodsWidget {...props} />
));
