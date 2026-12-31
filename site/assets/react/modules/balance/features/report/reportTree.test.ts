import { describe, expect, it } from 'vitest';
import type { ReportRow } from './report.types';
import { changeOf, sections, toNodes, withoutZero } from './reportTree';

const row = (id: string, parentId: string | null, amount: string, compareAmount: string | null, type: ReportRow['type'] = 'asset'): ReportRow => ({ id, parentId, name: id, type, amount, compareAmount });
const rows = [
    row('current', null, '100', '0'),
    row('money', 'current', '0', '0'),
    row('stock', 'current', '100', '0'),
    row('mutual', null, '0', '0'),
    row('plus', 'mutual', '500', '0'),
    row('minus', 'mutual', '-500', '0'),
    row('empty', null, '0', '0'),
    row('empty-child', 'empty', '0', '0'),
    row('gone', null, '0', '700'),
    row('capital', null, '100', null, 'passive'),
];
const ids = (nodes: readonly { id: string }[]): string[] => nodes.map(({ id }) => id);

describe('withoutZero', () => {
    it('убирает строки с нулём на обе даты, но не группу с ненулевыми статьями', () => {
        expect(ids(withoutZero(toNodes(rows)))).toEqual(['current', 'stock', 'mutual', 'plus', 'minus', 'gone', 'capital']);
    });

    it('без сравнения решает только остаток на дату', () => {
        expect(ids(withoutZero(toNodes([row('a', null, '0', null), row('b', null, '1', null)])))).toEqual(['b']);
    });
});

describe('changeOf', () => {
    it('разница; нет изменения или сравнения — null', () => {
        expect(changeOf({ now: 5n, was: 8n })).toBe(-3n);
        expect(changeOf({ now: 5n, was: 5n })).toBeNull();
        expect(changeOf({ now: 5n, was: null })).toBeNull();
    });

    it('не теряет точность больших сумм', () => {
        expect(changeOf(toNodes([row('a', null, '9007199254740993', '1')])[0] ?? { now: 0n, was: null })).toBe(9007199254740992n);
    });
});

describe('sections', () => {
    const report = { asset: '100', passive: '100', compare: { date: '2026-11-30', started: true, asset: '700', passive: '700' } };

    it('делит стороны, раскрывает только открытые группы, итоги берёт с сервера', () => {
        const [asset, passive] = sections(report, withoutZero(toNodes(rows)), new Set(['current']));
        expect(asset?.rows.map(({ item, depth }) => [item.id, depth])).toEqual([['current', 0], ['stock', 1], ['mutual', 0], ['gone', 0]]);
        expect([asset?.now, asset?.was]).toEqual([100n, 700n]);
        expect(passive?.rows.map(({ item }) => item.id)).toEqual(['capital']);
    });

    it('без сравнения итога на прошлую дату нет', () => {
        expect(sections({ ...report, compare: null }, [], new Set())[0]?.was).toBeNull();
    });
});
