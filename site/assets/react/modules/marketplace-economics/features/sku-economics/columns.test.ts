import { describe, expect, it } from 'vitest';
import { columnsFor, firstDir, headerGroups, isSortId, toggleHidden, visibleColumns } from './columns';

const ids = (columns: readonly { id: string }[]): string[] => columns.map((column) => column.id);

describe('columnsFor', () => {
    it('без разнесения нет СМ3, склада и ABC по прибыли, «СМ2, %» обязателен', () => {
        const columns = columnsFor(false);
        expect(ids(columns)).not.toEqual(expect.arrayContaining(['abcProfit']));
        expect(ids(columns).filter((id) => ['overhead', 'full', 'fullPct', 'abcProfit'].includes(id))).toEqual([]);
        expect(columns.find((column) => column.id === 'md2Pct')?.required).toBe(true);
    });

    it('с разнесением итоговый уровень — СМ3, «СМ2, %» можно скрыть', () => {
        const columns = columnsFor(true);
        expect(ids(columns)).toEqual(expect.arrayContaining(['abcProfit', 'overhead', 'full', 'fullPct']));
        expect(columns.find((column) => column.id === 'md2Pct')?.required).toBe(false);
        expect(columns.filter((column) => column.required).map((column) => column.id)).toEqual(['sales', 'revenue', 'md1', 'md2', 'full', 'fullPct']);
    });
});

describe('visibleColumns и toggleHidden', () => {
    it('обязательная колонка видна, даже если её id лежит в скрытых', () => {
        const visible = visibleColumns(columnsFor(false), ['md2Pct', 'spp', 'нет-такой']);
        expect(ids(visible)).toContain('md2Pct');
        expect(ids(visible)).not.toContain('spp');
    });

    it('переключение не трогает id колонок другого вида', () => {
        expect(toggleHidden(['overhead'], 'spp')).toEqual(['overhead', 'spp']);
        expect(toggleHidden(['overhead', 'spp'], 'spp')).toEqual(['overhead']);
    });
});

describe('headerGroups', () => {
    it('группа сужается до показанных колонок, пустая исчезает', () => {
        const hidden = ['category', 'tags', 'revenueWithSpp', 'spp', 'vat'];
        const groups = headerGroups(visibleColumns(columnsFor(true), hidden));
        expect(groups.find((group) => group.name === 'Листинг')).toBeUndefined();
        expect(groups.find((group) => group.name === 'Выручка')?.span).toBe(2);
        expect(groups.reduce((sum, group) => sum + group.span, 0)).toBe(columnsFor(true).length - hidden.length);
    });
});

describe('сортировка', () => {
    it('текст начинает с возрастания, числа и ABC — с убывания', () => {
        expect(firstDir('title')).toBe('asc');
        expect(firstDir('tags')).toBe('asc');
        expect(firstDir('md2')).toBe('desc');
        expect(firstDir('abcRevenue')).toBe('desc');
    });

    it('id сортировки — колонка отчёта, sku или title', () => {
        expect(isSortId('commission')).toBe(true);
        expect(isSortId('sku')).toBe(true);
        expect(isSortId('salesQty')).toBe(false);
        expect(isSortId(null)).toBe(false);
    });
});
