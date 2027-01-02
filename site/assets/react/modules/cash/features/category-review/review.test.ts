import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { ReviewBar } from './ReviewBar';
import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import type { Review, ReviewRow } from './review.api';
import { aiOpinion, decisionError, isPageDone, isRefusal, mergeDecision, progressOf, sectionsOf, thresholdOf } from './review';

const row = (id: string, patch: Partial<ReviewRow> = {}): ReviewRow => ({
    id, version: 'v', undo_version: 'u', kind: 'queue', occurred_at: '2026-11-10', amount: '100.00', currency: 'RUB', direction: 'OUTFLOW', description: null, counterparty: null,
    category: 'Аренда', source: 'Вручную', multi_split: false, own: false, ai_category: null, ai_agrees: false, reasons: [], suggestions: [], verdict: null, ...patch,
});
const review = (items: ReviewRow[], patch: Partial<Review> = {}): Review => ({
    month: '2026-11', months: [], closed: false, items, total: items.length, page: 1, limit: 50, counts: { queue: { total: 3, pending: 2 }, sample: { total: 2, pending: 2 } }, groups: [],
    materiality: { threshold: null, source: 'top', auto_threshold: null, top_size: 10 }, ai_check: { refusal: null, checked: 0, disagreed: 0 }, totals: [], accuracy: [], accuracy_days: 100, history: [], ...patch,
});

describe('review', () => {
    it('replaces decided rows in place and takes the counters from the answer', () => {
        const view = review([row('a'), row('b'), row('c')], { page: 2, total: 53 });
        const answer = review([row('b', { verdict: 'confirmed' })], { counts: { queue: { total: 3, pending: 1 }, sample: { total: 2, pending: 2 } } });

        const merged = mergeDecision(view, answer, ['b']);

        expect(merged.items.map((item) => [item.id, item.verdict])).toEqual([['a', null], ['b', 'confirmed'], ['c', null]]);
        expect([merged.page, merged.total, progressOf(merged)]).toEqual([2, 53, { decided: 2, total: 5 }]);
    });

    it('drops a row that left the review and keeps rows of other pages out', () => {
        const merged = mergeDecision(review([row('a'), row('b')]), review([row('z', { verdict: 'corrected' })]), ['b', 'z']);
        expect(merged.items.map((item) => item.id)).toEqual(['a']);
    });

    it('knows when the page has nothing left to decide', () => {
        expect(isPageDone(review([row('a', { verdict: 'confirmed' }), row('b')]))).toBe(false);
        expect(isPageDone(review([row('a', { verdict: 'confirmed' })]))).toBe(true);
    });

    it('splits rows into sections with counters of the whole month', () => {
        const view = review([row('a'), row('b', { kind: 'sample' })]);
        expect(sectionsOf(view, false).map((s) => [s.kind, s.count, s.rows.length])).toEqual([['queue', 2, 1], ['sample', 2, 1]]);
        expect(sectionsOf(view, true)[0]?.count).toBe(3);
        expect(sectionsOf(review([]), false)).toEqual([]);
    });

    it('shows the AI opinion only when there is no button for it', () => {
        const suggestion = { category_id: 'x', name: 'Связь', label: 'ИИ 92%', from_ai: true };
        expect(aiOpinion(row('a', { ai_category: 'Связь' }))).toBe('Связь');
        expect(aiOpinion(row('a', { ai_category: 'Связь', suggestions: [suggestion] }))).toBeNull();
        expect(aiOpinion(row('a', { ai_category: 'Аренда', ai_agrees: true }))).toBeNull();
    });

    it('reads the threshold as typed by a person', () => {
        expect([thresholdOf(' '), thresholdOf('150 000,50'), thresholdOf('0'), thresholdOf('1,234'), thresholdOf('-5')]).toEqual([null, '150000.50', undefined, undefined, undefined]);
    });

    it('tells a refusal from a lost answer', () => {
        expect(isRefusal(new ApiError(422, 'c', 'x'))).toBe(true);
        expect(isRefusal(new ApiError(409, 'c', 'x'))).toBe(false);
        expect(isRefusal(new ApiError(500, 'c', 'x'))).toBe(false);
        expect(decisionError(new ApiError(409, 'c', 'Компания сменилась'))).toBe('Компания сменилась');
        expect(decisionError(new ApiError(0, 'c', 'x'))).toContain('Проверьте соединение');
    });
});

it('shows remaining decisions beside the disabled close button', () => {
    const noop = (): void => undefined;
    const html = renderToStaticMarkup(createElement(ReviewBar, {
        view: review([]), canWrite: true, waiting: false, showAll: false, hrefFor: () => '/', onMonth: noop, onShow: noop, onClose: noop, onThreshold: async () => undefined,
    }));
    expect(html).toContain('Осталось решить 4');
    expect(html).toContain('10 крупнейших');
});
