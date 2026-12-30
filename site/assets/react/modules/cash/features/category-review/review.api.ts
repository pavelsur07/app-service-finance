import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type Review = Schemas['CashCategoryReviewResponse'];
export type ReviewRow = Schemas['CashCategoryReviewRowResponse'];
export type ReviewGroup = Schemas['CashCategoryReviewGroupResponse'];
/** Операция и версия с экрана: другая сейчас — отказ. */
export type Seen = Pick<ReviewRow, 'id' | 'version'>;

const URL = '/api/cash/category-review';

export const reviewUrl = (search: string): string => `${URL}${search}`;
/** Одна операция со свежими счётчиками — перечитать строку после отказа. */
export const operationUrl = (month: string, id: string): string => `${URL}?month=${month}&operation=${id}`;

/** Изменяющие запросы: токен `cash_api` в X-CSRF-Token. Решения отвечают новым состоянием затронутых операций. */
export function reviewApi(csrfToken: string) {
    return {
        /** `categoryId` null — «Верно». */
        decide: (month: string, operations: readonly Seen[], categoryId: string | null): Promise<Review> => apiFetch(`${URL}/verdicts`, {
            method: 'POST',
            csrfToken,
            body: { month, operations: operations.map(({ id, version }) => ({ id, version })), category_id: categoryId },
        }),
        undo: (month: string, row: ReviewRow): Promise<Review> => apiFetch(`${URL}/undo`, { method: 'POST', csrfToken, body: { month, id: row.id, version: row.undo_version } }),
        close: (month: string, reviewId: string): Promise<{ checked: number; corrected: number }> => apiFetch(`${URL}/close`, { method: 'POST', csrfToken, body: { month, review_id: reviewId } }),
        saveThreshold: (threshold: string | null): Promise<void> => apiFetch(`${URL}/materiality`, { method: 'PUT', csrfToken, body: { threshold } }),
        aiCheck: (month: string): Promise<void> => apiFetch(`${URL}/ai-check`, { method: 'POST', csrfToken, body: { month } }),
    };
}

export type ReviewApi = ReturnType<typeof reviewApi>;
