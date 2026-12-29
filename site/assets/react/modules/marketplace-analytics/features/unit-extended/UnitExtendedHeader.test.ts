import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { buyoutBreakdownTitle, buyoutCells } from './buyoutColumns';
import { UnitExtendedHeader } from './UnitExtendedHeader';
import type { BuyoutColumns } from './unitExtended.types';

const header = (showBuyouts: boolean, widths?: number[]): string => renderToStaticMarkup(createElement('table', null,
    createElement('thead', null, createElement(UnitExtendedHeader, {
        showBuyouts, sortField: 'revenue', sortDir: 'desc', onSort: () => undefined, widths,
    }))));
const labels = (html: string): string[] => [...html.matchAll(/<th[^>]*>(.*?)<\/th>/g)].map((m) => m[1].replace(/<[^>]+>/g, ''));

describe('UnitExtendedHeader', () => {
    it('отделяет расходы МП от расходов на выкуп', () => {
        const html = header(true);
        expect(html).toContain('до исключения самовыкупов');
        expect(html).toContain('Вознаграждение агента + стоимость невозвращённого товара');
        expect(html).not.toContain('входит в расходы на самовыкупы');
    });

    it('колонки самовыкупов собраны под группой, слово «самовыкупы» в них не повторяется', () => {
        const [, first, second] = header(true).split('<tr>');

        expect(first).toMatch(/<th[^>]*scope="colgroup"[^>]*colSpan="11"[^>]*><span[^>]*>Самовыкупы</);
        expect(first).toMatch(/<th[^>]*scope="colgroup"[^>]*colSpan="2"[^>]*><span[^>]*>Продвижение</);
        expect(labels(second)).toEqual([
            'Кол-во', 'Доля %', 'Выручка', 'Себест.', 'Комиссия', 'Логистика', 'Вознагр.', 'Потери', 'Расходы', 'Возврат тов.', 'Расход ед.',
            'Всего', 'ДРР общ. %',
        ]);
        expect(second.match(/<th[^>]*title="[^"]+"/g)).toHaveLength(13);
    });

    it('без самовыкупов шапка в одну строку', () => {
        const html = header(false);

        expect(html.match(/<tr>/g)).toHaveLength(1);
        expect(html).not.toContain('colgroup');
        expect(html).not.toContain('rowSpan="2"');
    });

    it('копия шапки берёт ширины в порядке ячеек DOM: сначала первая строка, затем колонки групп', () => {
        const count = labels(header(false)).length;
        const [, first, second] = header(true, Array.from({ length: count + 13 }, (_, i) => 100 + i)).split('<tr>');

        expect(first).toContain(`width:${100 + count - 1}px`);
        expect(second).toMatch(new RegExp(`^<th[^>]*style="width:${100 + count}px`));
        expect(second).toContain(`width:${100 + count + 12}px`);

        const total = (from: number, to: number): number => Array.from({ length: to - from }, (_, i) => 100 + from + i).reduce((a, b) => a + b, 0);
        const base = total(0, count - 1);
        expect(first).toContain(`--unit-group-left:${base}px;--unit-group-width:${total(count, count + 11)}px`);
        expect(first).toContain(`--unit-group-left:${base + total(count, count + 11)}px;--unit-group-width:${total(count + 11, count + 13)}px`);
    });
});

describe('buyoutBreakdownTitle', () => {
    it('делит расход по целям, только когда есть возврат товара', () => {
        expect(buyoutBreakdownTitle({ buyoutExpense: 500 })).toBe('Состав расходов на самовыкупы');
        expect(buyoutBreakdownTitle({ buyoutExpense: 500, buyoutGoodsReturn: 200 }).replace(/\s/g, ' '))
            .toBe('Состав расходов на самовыкупы: продвижение — 300,00 ₽, возврат товара — 200,00 ₽');
    });
});

describe('buyoutCells', () => {
    it('не предлагает раскрывать пустой состав расходов', () => {
        const cells = buyoutCells({ buyoutQty: 2, buyoutExpense: 0 }, { isExpanded: false, onToggle: () => undefined });
        expect(renderToStaticMarkup(createElement('tr', null, cells))).not.toContain('<button');
    });

    it('суммы в целых рублях, точная — в подсказке', () => {
        const row = { buyoutQty: 2, buyoutRevenue: 1234.56, buyoutShare: 12.5 } as unknown as BuyoutColumns;
        const html = renderToStaticMarkup(createElement('table', null, createElement('tbody', null, createElement('tr', null, buyoutCells(row)))))
            .replace(/\s/g, ' ');

        expect(html).toMatch(/<td[^>]*title="1 234,56 ₽"[^>]*>1 235 ₽<\/td>/);
        expect(html).toContain('>12,5%<');
        expect(html.match(/<td/g)).toHaveLength(13);
    });
});
