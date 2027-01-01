import { ConnectionWidget } from '@/react/modules/onec/features/connection/ConnectionWidget';
import type { ConnectionPageProps } from '@/react/modules/onec/features/connection/connection.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `onec-connection` на странице «Подключение 1С» (templates/onec/card.html.twig). Только монтирование. */
mountIsland<ConnectionPageProps>('onec-connection', 'Подключение 1С', (props) => (
    <ConnectionWidget {...props} />
));
