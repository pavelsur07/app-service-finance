import { formatDateRu } from '@/react/shared/period/periodPresets';
import { pluralRu } from '@/react/shared/format/plural';
import type { ReportSync } from './report.types';

export const hasSyncProblems = (sync: ReportSync): boolean => sync.pending > 0 || sync.issues > 0 || sync.oldSnapshots > 0;

/** Что мешает балансу быть полным — только ненулевые части. */
export function syncProblems(sync: ReportSync): string {
    const stores = sync.oldSnapshots === 1 ? 'одного склада' : `${sync.oldSnapshots} ${pluralRu(sync.oldSnapshots, ['склада', 'складов', 'складов'])}`;

    return [
        sync.pending > 0 && `В обработке: ${sync.pending}.`,
        sync.issues > 0 && `Требуют внимания: ${sync.issues}.`,
        sync.oldSnapshots > 0 && `Остатки ${stores} — за ${sync.oldSnapshotDate === null ? 'более раннюю дату' : formatDateRu(sync.oldSnapshotDate)}.`,
    ].filter((part) => part !== false).join(' ');
}
