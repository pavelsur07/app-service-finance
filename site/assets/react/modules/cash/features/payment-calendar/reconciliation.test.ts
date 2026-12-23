import { expect, it } from 'vitest';
import { defaults, selectPair, totals } from './reconciliation';
import type { Pair } from './reconciliation';

const exact: Pair = { key: 'a', plan: 'plan1', transaction: 'tx1', kind: 'exact' };
const second: Pair = { key: 'b', plan: 'plan2', transaction: 'tx2', kind: 'probable' };
const conflict: Pair = { key: 'c', plan: 'plan2', transaction: 'tx1', kind: 'ambiguous' };
const missing: Pair = { key: 'd', plan: 'plan3', transaction: null, kind: 'missing' };

it('по умолчанию выбраны только точные пары, не более 100', () => {
    expect(defaults([exact, second, missing])).toEqual({ a: 'auto' });
    expect(Object.keys(defaults(Array.from({ length: 102 }, (_, i) => ({ ...exact, key: String(i) }))))).toHaveLength(100);
});
it('при ручном выборе исключает конфликт и по плану, и по факту', () => {
    const rows = [exact, second, conflict, missing];
    const chosen = selectPair(rows, { a: 'confirm', b: 'confirm' }, conflict, 'confirm');
    expect(chosen).toEqual({ c: 'confirm' });
    expect(selectPair(rows, chosen, conflict, 'skip')).toEqual({});
    expect(selectPair(rows, { a: 'reject' }, conflict, 'confirm')).toEqual({ a: 'reject', c: 'confirm' });
});
it('считает планы, а не количество вариантов', () => {
    expect(totals([exact, conflict, { ...conflict, key: 'e' }, missing])).toEqual({
        exact: 1, probable: 0, ambiguous: 1, missing: 1,
    });
});
