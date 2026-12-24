import { describe, expect, it } from 'vitest';
import type { TreeItem } from './tree';
import { defaultOpen, parentIds, visibleRows } from './tree';

const item = (id: string, parentId: string | null, name: string, code: string | null = null): TreeItem => ({ id, parentId, name, code });
const items = [
    item('rev', null, 'Выручка'),
    item('mp', 'rev', 'Маркетплейсы'),
    item('wb', 'mp', 'Приём платежей', 'REV_WB'),
    item('shop', 'rev', 'Шоурум'),
    item('kpi', null, 'Маржа'),
];
const names = (open: string[], query = ''): string[] => visibleRows(items, new Set(open), query).map((row) => row.item.id);

describe('visibleRows', () => {
    it('показывает только раскрытые ветки', () => {
        expect(names([])).toEqual(['rev', 'kpi']);
        expect(names(defaultOpen(items))).toEqual(['rev', 'mp', 'shop', 'kpi']);
        expect(names(parentIds(items))).toEqual(['rev', 'mp', 'wb', 'shop', 'kpi']);
    });

    it('считает прямых потомков, глубину и крайние позиции', () => {
        const rows = visibleRows(items, new Set(['rev']), '');
        expect(rows.map((r) => [r.item.id, r.depth, r.childCount, r.open, r.first, r.last])).toEqual([
            ['rev', 0, 2, true, true, false],
            ['mp', 1, 1, false, true, false],
            ['shop', 1, 0, false, false, true],
            ['kpi', 0, 0, false, false, true],
        ]);
    });

    it('ищет по названию и коду без регистра и «ё», оставляет предков', () => {
        expect(names([], ' ПРИЕМ ')).toEqual(['rev', 'mp', 'wb']);
        expect(names([], 'rev_w')).toEqual(['rev', 'mp', 'wb']);
        expect(visibleRows(items, new Set(), 'rev_w').map((r) => r.hit)).toEqual([false, false, true]);
        expect(names([], 'нет такой')).toEqual([]);
    });

    it('позиция среди соседей при поиске — настоящая, а не среди найденных', () => {
        const [, shop] = visibleRows(items, new Set(), 'шоурум');
        expect(shop).toMatchObject({ first: false, last: true });
    });
});
