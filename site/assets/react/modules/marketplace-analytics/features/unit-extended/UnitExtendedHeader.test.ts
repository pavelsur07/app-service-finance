import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { buyoutCells } from './buyoutColumns';
import { UnitExtendedHeader } from './UnitExtendedHeader';
import type { BuyoutColumns } from './unitExtended.types';

const header = (showBuyouts: boolean, widths?: number[]): string => renderToStaticMarkup(createElement('table', null,
    createElement('thead', null, createElement(UnitExtendedHeader, {
        showBuyouts, sortField: 'revenue', sortDir: 'desc', onSort: () => undefined, widths,
    }))));
const labels = (html: string): string[] => [...html.matchAll(/<th[^>]*>(.*?)<\/th>/g)].map((m) => m[1].replace(/<[^>]+>/g, ''));

describe('UnitExtendedHeader', () => {
    it('колонки самовыкупов собраны под группой, слово «самовыкупы» в них не повторяется', () => {
        const [, first, second] = header(true).split('<tr>');

        expect(first).toMatch(/<th[^>]*scope="colgroup"[^>]*colSpan="10"[^>]*><span[^>]*>Самовыкупы</);
        expect(first).toMatch(/<th[^>]*scope="colgroup"[^>]*colSpan="2"[^>]*><span[^>]*>Продвижение</);
        expect(labels(second)).toEqual([
            'Кол-во', 'Доля %', 'Выручка', 'Себест.', 'Комиссия', 'Логистика', 'Вознагр.', 'Потери', 'Расходы', 'Расход ед.',
            'Всего', 'ДРР общ. %',
        ]);
        expect(second.match(/<th[^>]*title="[^"]+"/g)).toHaveLength(12);
    });

    it('без самовыкупов шапка в одну строку', () => {
        const html = header(false);

        expect(html.match(/<tr>/g)).toHaveLength(1);
        expect(html).not.toContain('colgroup');
        expect(html).not.toContain('rowSpan="2"');
    });

    it('копия шапки берёт ширины в порядке ячеек DOM: сначала первая строка, затем колонки групп', () => {
        const count = labels(header(false)).length;
        const [, first, second] = header(true, Array.from({ length: count + 12 }, (_, i) => 100 + i)).split('<tr>');

        expect(first).toContain(`width:${100 + count - 1}px`);
        expect(second).toMatch(new RegExp(`^<th[^>]*style="width:${100 + count}px`));
        expect(second).toContain(`width:${100 + count + 11}px`);

        const total = (from: number, to: number): number => Array.from({ length: to - from }, (_, i) => 100 + from + i).reduce((a, b) => a + b, 0);
        const base = total(0, count - 1);
        expect(first).toContain(`--unit-group-left:${base}px;--unit-group-width:${total(count, count + 10)}px`);
        expect(first).toContain(`--unit-group-left:${base + total(count, count + 10)}px;--unit-group-width:${total(count + 10, count + 12)}px`);
    });
});

describe('buyoutCells', () => {
    it('суммы в целых рублях, точная — в подсказке', () => {
        const row = { buyoutQty: 2, buyoutRevenue: 1234.56, buyoutShare: 12.5 } as unknown as BuyoutColumns;
        const html = renderToStaticMarkup(createElement('table', null, createElement('tbody', null, createElement('tr', null, buyoutCells(row)))))
            .replace(/\s/g, ' ');

        expect(html).toMatch(/<td[^>]*title="1 234,56 ₽"[^>]*>1 235 ₽<\/td>/);
        expect(html).toContain('>12,5%<');
        expect(html.match(/<td/g)).toHaveLength(12);
    });
});
