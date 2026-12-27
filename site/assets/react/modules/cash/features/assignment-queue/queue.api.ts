import { apiFetch } from '@/api/client';
import { BATCH_LIMIT, isSelectable, queueUrl } from './queue';
import type { QueueState } from './queue';
import type { Batch, Plan, QueuePage, QueueRow } from './queue.types';

const BATCHES = '/api/cash/assignment-batches';
const GROUP_PAGE = 200;

export const LAST_BATCH_URL = `${BATCHES}/last`;
export const groupUrl = (state: QueueState, group: string, page = 1): string => queueUrl({ ...state, page }, GROUP_PAGE, group);

/** Все доступные строки группы: сервер отдаёт не больше 200 за раз. */
export async function groupRows(state: QueueState, group: string, signal?: AbortSignal): Promise<QueueRow[]> {
    const rows: QueueRow[] = [];
    for (let page = 1; (page - 1) * GROUP_PAGE <= BATCH_LIMIT; page += 1) {
        const part = await apiFetch<QueuePage>(groupUrl(state, group, page), { signal });
        rows.push(...part.rows);
        if (rows.length >= part.total || part.rows.length === 0) break;
    }

    return rows.filter(isSelectable);
}

/** Изменяющие запросы: токен `cash_api` в X-CSRF-Token. */
export function assignmentApi(csrfToken: string) {
    const post = <T>(url: string, body?: unknown): Promise<T> => apiFetch<T>(url, { method: 'POST', body, csrfToken });

    return {
        prepare: (categoryId: string, ids: string[]): Promise<Plan> => post(BATCHES, { category_id: categoryId, ids }),
        confirm: (plan: Plan, key: string): Promise<Batch> => post(`${BATCHES}/${plan.id}/confirm`, { key, ids: plan.items.map((item) => item.id) }),
        undo: (id: string): Promise<Batch> => post(`${BATCHES}/${id}/undo`),
    };
}
