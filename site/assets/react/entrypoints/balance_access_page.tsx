import { AccessWidget } from '@/react/modules/balance/features/access/AccessWidget';
import type { AccessPageProps } from '@/react/modules/balance/features/access/AccessWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-access` на странице «Права доступа» (templates/balance/access.html.twig). Только монтирование. */
mountIsland<AccessPageProps>('balance-access', 'Права доступа', (props) => (
    <AccessWidget {...props} />
));
