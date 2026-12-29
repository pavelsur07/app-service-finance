import { describe, expect, it } from 'vitest';
import { pct, stockQty } from './format';
import { columnsFor, firstDir, headerGroups, isSortId, toggleHidden, visibleColumns } from './columns';

const ids = (columns: readonly { id: string }[]): string[] => columns.map((column) => column.id);

describe('columnsFor', () => {
    it('поясняет расход самовыкупа', () => {
        const column = columnsFor(true, true).find(({ id }) => id === 'selfBuyout');
        expect(column?.hint).toContain('Вознаграждение агента + стоимость невозвращённого товара');
    });

    it('в каждом режиме ставит долю выручки рядом с суммой и позволяет скрыть её отдельно', () => {
        for (const allocated of [true, false]) {
            for (const selfBuyouts of [true, false]) {
                const columns = columnsFor(allocated, selfBuyouts);
                for (const id of [
                    'costPriceSold', 'costPriceReturns', 'commission', 'logisticsTo', 'logisticsBack',
                    'acquiring', 'otherMd1', 'advertising', 'subscriptions', 'otherPromotion',
                ]) {
                    const index = ids(columns).indexOf(id);
                    const share = id + 'Pct';
                    expect(columns[index + 1]).toMatchObject({
                        id: share, metric: columns[index].metric + '_pct', kind: 'percent',
                        group: columns[index].group, decimals: 2,
                    });
                    expect(isSortId(share)).toBe(true);
                    const visible = ids(visibleColumns(columns, [share]));
                    expect(visible).toContain(id);
                    expect(visible).not.toContain(share);
                }
            }
        }
    });

    it('показывает долю сразу после себестоимости продаж в обоих режимах', () => {
        for (const allocated of [true, false]) {
            const columns = columnsFor(allocated);
            expect(columns[ids(columns).indexOf('costPriceSold') + 1]).toMatchObject({
                id: 'costPriceSoldPct', metric: 'cost_price_sold_pct', short: 'Себес. %', kind: 'percent',
                hint: expect.stringContaining('Итоговая себестоимость'),
            });
        }
        expect([pct(40, 2), pct(43.33, 2), pct(null, 2), pct(40)]).toEqual(['40,00 %', '43,33 %', '—', '40,0 %']);
    });

    it('оба режима показывают возвраты, остатки, статьи продвижения и расчёты на единицу', () => {
        for (const allocated of [true, false]) {
            const keys = ids(columnsFor(allocated));
            expect(keys).toEqual(expect.arrayContaining([
                'supplierSku', 'returnsQty', 'returnsAmount', 'stockQty', 'stockValue', 'totalCosts',
                'advertising', 'subscriptions', 'otherPromotion', 'md1PerUnit', 'md2PerUnit', 'commissionPerUnit',
            ]));
            expect(keys.includes('roi')).toBe(allocated);
            expect(keys.includes('fullPerUnit')).toBe(allocated);
            expect(new Set(keys).size).toBe(keys.length);
        }
        expect(firstDir('supplierSku')).toBe('asc');
    });

    it('отличает неизвестный остаток от нуля и сохраняет тысячные доли', () => {
        expect([null, 0, 3.25, 0.001].map(stockQty)).toEqual(['—', '0', '3,25', '0,001']);
    });

    it('без разнесения нет СМ3, склада и ABC по прибыли, «СМ2, %» обязателен', () => {
        const columns = columnsFor(false);
        expect(ids(columns)).not.toEqual(expect.arrayContaining(['abcProfit']));
        expect(ids(columns).filter((id) => ['overhead', 'full', 'fullPct', 'abcProfit'].includes(id))).toEqual([]);
        expect(columns.find((column) => column.id === 'md2Pct')?.required).toBe(true);
    });

    it('колонки самовыкупов — только в управленческом виде, необязательные', () => {
        const sb = ['costPriceSelfBuyout', 'selfBuyoutQty', 'selfBuyout', 'selfBuyoutPerUnit', 'selfBuyoutShare', 'goodsReturn'];
        expect(ids(columnsFor(true)).filter((id) => sb.includes(id))).toEqual(sb);
        expect(ids(columnsFor(false, false)).filter((id) => sb.includes(id))).toEqual([]);
        expect(columnsFor(true).filter((column) => sb.includes(column.id) && column.required)).toEqual([]);
        expect(isSortId('selfBuyoutShare')).toBe(true);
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
        const hidden = ['supplierSku', 'category', 'tags', 'revenueWithSpp', 'spp', 'vat'];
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
