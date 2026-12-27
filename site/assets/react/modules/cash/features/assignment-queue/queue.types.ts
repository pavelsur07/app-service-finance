import type { components } from '@/api/schema';
import type { CategoryRef, NamedRef } from '../transactions-list/filters';

export type QueuePage = components['schemas']['CashAssignmentQueueResponse'];
export type QueueRow = QueuePage['rows'][number];
export type QueueGroup = QueuePage['groups'][number];
export type QueueSubgroup = QueueGroup['subgroups'][number];
export type Suggestion = QueueRow['suggestions'][number];
export type Total = QueuePage['summary']['statuses'][number]['totals'][number];
export type Plan = components['schemas']['CashAssignmentPlanResponse'];
export type Batch = components['schemas']['CashAssignmentBatchResponse'];

/** Пропсы острова `cash-assignment` из `templates/transaction/assign.html.twig`. */
export interface AssignmentPageProps {
    companyId: string;
    csrfToken: string;
    canWrite: boolean;
    accounts: NamedRef[];
    categories: CategoryRef[];
    recentCategoryIds: string[];
}
