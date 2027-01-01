import { TargetWidget } from '@/react/modules/balance/features/target/TargetWidget';
import type { TargetPageProps } from '@/react/modules/balance/features/target/TargetWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-target` на странице «Установить остаток» (templates/balance/target.html.twig). Только монтирование. */
mountIsland<TargetPageProps>('balance-target', 'Установить остаток', (props) => (
    <TargetWidget {...props} />
));
