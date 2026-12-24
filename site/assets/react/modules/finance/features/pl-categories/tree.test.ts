import { describe, expect, it } from 'vitest';
import type { Category } from './plCategories.types';
import { defaultOpen, formulaText, parentIds, totalText, unknownCodesText, usageText, visibleRows } from './tree';

const item = (id: string, parentId: string | null, over: Partial<Category> = {}): Category => ({
    id, parentId, name: id, type: 'LEAF_INPUT', flow: 'EXPENSE', code: null, formula: null, unknownCodes: [], subtracted: false,
    canHaveChildren: true, documentOperations: 0, links: 0, blockedReason: null, exitLinks: [], usedInFormulas: [], ...over,
});
const items = [
    item('rev', null, { name: 'Выручка', type: 'SUBTOTAL' }),
    item('mp', 'rev', { name: 'Маркетплейсы', type: 'SUBTOTAL' }),
    item('wb', 'mp', { name: 'Приём платежей', code: 'REV_WB' }),
    item('shop', 'rev', { name: 'Шоурум' }),
    item('kpi', null, { name: 'Маржа', type: 'KPI' }),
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

describe('подписи', () => {
    it('использование — только у статей', () => {
        expect(usageText(item('a', null, { documentOperations: 312, links: 1 }))).toBe('312 операций, 1 связь');
        expect(usageText(item('a', null, { links: 2 }))).toBe('2 связи');
        expect(usageText(item('a', null))).toBe('не используется');
        expect(usageText(item('a', null, { type: 'SUBTOTAL' }))).toBe('');
    });

    it('итог, формула и неизвестные коды', () => {
        expect(totalText(items)).toBe('5 статей · 1 показатель');
        expect(formulaText('A - B * 100')).toBe('= A − B × 100');
        expect(unknownCodesText(['X'])).toBe('неизвестный код X');
        expect(unknownCodesText(['X', 'Y'])).toBe('неизвестные коды X, Y');
    });
});
