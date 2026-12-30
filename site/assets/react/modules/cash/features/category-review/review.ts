import { ApiError } from '@/api/client';
import { parseAmount } from '../operation/operationForm';
import type { Review, ReviewRow } from './review.api';

/**
 * Ответ на решение поверх страницы: строки `ids` заменяются на месте (выпавшие из проверки уходят),
 * счётчики, группы и сводки — из ответа. Список, страница и число строк — прежние: решённая строка не прыгает.
 */
export function mergeDecision(view: Review, response: Review, ids: readonly string[]): Review {
    const fresh = new Map(response.items.map((row) => [row.id, row]));
    const { page, total, limit } = view;

    return {
        ...response,
        page,
        total,
        limit,
        items: view.items.flatMap((row) => {
            if (!ids.includes(row.id)) {
                return [row];
            }
            const next = fresh.get(row.id);

            return next === undefined ? [] : [next];
        }),
    };
}

export interface Progress { decided: number; total: number }

export function progressOf({ counts: { queue, sample } }: Review): Progress {
    const total = queue.total + sample.total;

    return { total, decided: total - queue.pending - sample.pending };
}

/** На странице нерешённых не осталось — пора показать следующие. */
export const isPageDone = (view: Review): boolean => view.items.every((row) => row.verdict !== null);

export interface Section { kind: ReviewRow['kind']; title: string; count: number; rows: ReviewRow[] }

/** Очередь, затем выборка; `count` — по всему месяцу в текущем режиме. */
export function sectionsOf(view: Review, showAll: boolean): Section[] {
    return ([['queue', 'Требуют проверки'], ['sample', 'Случайная выборка']] as const)
        .map(([kind, title]) => ({ kind, title, count: view.counts[kind][showAll ? 'total' : 'pending'], rows: view.items.filter((row) => row.kind === kind) }))
        .filter((section) => section.rows.length > 0);
}

/** Мнение ИИ без кнопки: предложенную им статью выбрать нельзя (группа, архив). */
export function aiOpinion(row: ReviewRow): string | null {
    return row.ai_category !== null && !row.ai_agrees && !row.suggestions.some((s) => s.from_ai) ? row.ai_category : null;
}

/** Пустое поле — null (считать от оборота); undefined — не сумма больше нуля. */
export function thresholdOf(raw: string): string | null | undefined {
    if (raw.trim() === '') {
        return null;
    }
    const amount = parseAmount(raw);

    return amount !== null && /^\d{1,16}(\.\d{1,2})?$/.test(amount) && /[1-9]/.test(amount) ? amount : undefined;
}

/** Сервер отказал по существу (статью сменили, месяц закрыт, операции нет): показанное устарело. */
export const isRefusal = (error: unknown): boolean => error instanceof ApiError && (error.status === 422 || error.status === 404);

/** Сбой сети и 5xx: решение могло и записаться, повтор безопасен — сервер сверяет версию. */
export function decisionError(error: unknown): string {
    return error instanceof ApiError && error.status >= 400 && error.status < 500 ? error.message : 'Не удалось сохранить. Проверьте соединение и повторите.';
}

export const capitalize = (text: string): string => text.charAt(0).toUpperCase() + text.slice(1);
