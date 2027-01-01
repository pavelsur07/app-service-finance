import { SetupWidget } from '@/react/modules/balance/features/setup/SetupWidget';
import type { SetupPageProps } from '@/react/modules/balance/features/setup/SetupWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-setup` на странице «Начало учёта» (templates/balance/setup.html.twig). Только монтирование. */
mountIsland<SetupPageProps>('balance-setup', 'Начало учёта', (props) => (
    <SetupWidget {...props} />
));
