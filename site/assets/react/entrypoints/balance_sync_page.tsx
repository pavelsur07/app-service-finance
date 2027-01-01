import { SyncWidget } from '@/react/modules/balance/features/sync/SyncWidget';
import type { SyncPageProps } from '@/react/modules/balance/features/sync/SyncWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-sync` на странице «Синхронизация» (templates/balance/sync.html.twig). Только монтирование. */
mountIsland<SyncPageProps>('balance-sync', 'Синхронизация', (props) => (
    <SyncWidget {...props} />
));
