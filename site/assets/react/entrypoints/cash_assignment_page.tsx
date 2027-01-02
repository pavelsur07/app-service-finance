import '@/styles/pages/cash.css';
import { AssignmentQueueWidget } from '@/react/modules/cash/features/assignment-queue/AssignmentQueueWidget';
import type { AssignmentPageProps } from '@/react/modules/cash/features/assignment-queue/queue.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cash-assignment` на странице «Разнести операции» (templates/transaction/assign.html.twig). Только монтирование. */
mountIsland<AssignmentPageProps>('cash-assignment', 'Разнести операции', (props) => (
    <AssignmentQueueWidget {...props} />
));
