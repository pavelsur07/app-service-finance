import { HistoryWidget } from '@/react/modules/balance/features/history/HistoryWidget';
import type { HistoryPageProps } from '@/react/modules/balance/features/history/HistoryWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-history` на странице «История изменений» (templates/balance/audit.html.twig). Только монтирование. */
mountIsland<HistoryPageProps>('balance-history', 'История изменений', (props) => (
    <HistoryWidget {...props} />
));
