import { describe, expect, it } from 'vitest';
import { countReasons, groupBlock, queueSearch, queueUrl, readQueue, selectionFlow, suggestedCategories, tabCounts, totalsOf, totalsText } from './queue';
import type { QueueRow } from './queue.types';

const NBSP = '\xa0';
const row = (id: string, patch: Partial<QueueRow> = {}): QueueRow => ({
    id, status: 'unassigned', occurred_at: '2026-12-01', direction: 'OUTFLOW', currency: 'RUB', amount: '10.00', open_amount: '10.00',
    description: null, account: { id: 'a', name: 'Счёт' }, counterparty: null, project_name: null, suggestions: [], conflict: false, processing: false, group: 'g', ...patch,
});
const map = (...rows: QueueRow[]): Map<string, QueueRow> => new Map(rows.map((r) => [r.id, r]));

describe('адрес очереди', () => {
    it('берёт фильтры реестра, кроме статьи, и помнит вкладку, вид и страницу', () => {
        const state = readQueue('?importId=i1&categoryId=c1&onlyUnallocated=1&tab=choice&view=rows&page=2');
        expect(state).toEqual({ filters: { importId: 'i1' }, tab: 'choice', view: 'rows', page: 2 });
        expect(readQueue(queueSearch(state))).toEqual(state);
    });
    it('неизвестная вкладка — первая; значения по умолчанию в адрес не пишутся', () => {
        const state = readQueue('?tab=foo&view=bar');
        expect(state).toMatchObject({ tab: 'open', view: 'groups', page: 1 });
        expect(queueSearch(state)).toBe('');
    });
    it('строки группы запрашиваются в той же вкладке', () => {
        expect(queueUrl(readQueue('?tab=suggested'), 200, 'k')).toBe('/api/cash/assignment-queue?tab=suggested&view=rows&limit=200&group=k');
    });
});

describe('суммы выбора', () => {
    it('не складывает валюты и направления и не теряет копейки', () => {
        const totals = totalsOf([row('1', { open_amount: '0.10' }), row('2', { open_amount: '0.20' }), row('3', { currency: 'USD', direction: 'INFLOW', open_amount: '500.00' })]);
        expect(totals.map((t) => [t.currency, t.direction, t.count, t.amount])).toEqual([['RUB', 'OUTFLOW', 2, '0.30'], ['USD', 'INFLOW', 1, '500.00']]);
        expect(totalsText(totals)).toBe('−0,30 ₽ · +500 $');
        expect(totalsText(totalsOf([row('1', { open_amount: '25000.00' })]))).toBe(`−25${NBSP}000 ₽`);
    });
});

describe('выбор статьи', () => {
    it('направление известно, только когда оно одно', () => {
        expect(selectionFlow(map(row('1')))).toBe('out');
        expect(selectionFlow(map(row('1'), row('2', { direction: 'INFLOW' })))).toBeNull();
        expect(selectionFlow(map())).toBeNull();
    });
    it('подходящие статьи — без повторов, частые первыми', () => {
        const s = (id: string): QueueRow['suggestions'][number] => ({ source: 'ai', id: 's', name: null, category_id: id, category_name: id.toUpperCase(), confidence_percent: 90, needs_review: false });
        expect(suggestedCategories(map(row('1', { suggestions: [s('a')] }), row('2', { suggestions: [s('b'), s('b')] }), row('3', { suggestions: [s('b')] })))).toEqual([{ id: 'b', name: 'B' }, { id: 'a', name: 'A' }]);
    });
});

describe('выбор группы целиком', () => {
    it.each([
        [{ uniform: true, selectable: 0 }, 0, 'Нет доступных операций'],
        [{ uniform: false, selectable: 3 }, 0, 'Нет общего признака — выберите операции по одной'],
        [{ uniform: true, selectable: 500 }, 0, null],
        [{ uniform: true, selectable: 501 }, 0, 'За раз — до 500 операций. Сузьте отбор или снимите часть выбора'],
        [{ uniform: true, selectable: 1 }, 500, 'За раз — до 500 операций. Сузьте отбор или снимите часть выбора'],
    ])('%j при выбранных %i → %s', (part, selected, expected) => {
        expect(groupBlock(part, selected)).toBe(expected);
    });
});

it('одинаковые причины исключения — одной строкой', () => {
    expect(countReasons(['Период закрыт', 'Перевод', 'Период закрыт'])).toEqual([{ message: 'Период закрыт', count: 2 }, { message: 'Перевод', count: 1 }]);
});

it('вкладки в сумме дают все операции без статьи', () => {
    const counts = tabCounts({
        statuses: [['suggested', 5], ['unassigned', 3], ['locked', 1], ['parts', 1], ['document', 1]].map(([status, count]) => ({ status: status as 'locked', count: count as number, totals: [] })),
        open_count: 11, conflicts: 2, processing: 0, open_from: null,
    });
    expect(counts).toEqual({ open: 11, suggested: 3, choice: 5, unavailable: 3 });
});
