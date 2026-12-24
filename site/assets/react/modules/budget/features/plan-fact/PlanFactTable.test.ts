import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { PlanFactCell, PlanFactPageProps, PlanFactRow } from './plan-fact.types';
import { PlanFactTable } from './PlanFactTable';

const cell: PlanFactCell = { plan: '1000.00', fact: '525.00', diff: '-475.00', percent: '-47.5', significant: true };
const row: PlanFactRow = { id: 'n', code: 'NET_PROFIT', name: 'Чистая прибыль', level: 1, type: 'SUBTOTAL', format: 'MONEY',
    cells: { '2027-01': cell, ytd: cell, total: cell } };
const base = {
    show: 'all', layout: 'columns', period: 'month', reportLinks: { '2027-01': '/report' },
    periodColumns: [{ key: '2027-01', kind: 'month', state: 'closed', months: ['2027-01'] }],
    ytd: { key: 'ytd', kind: 'ytd', state: 'closed', months: ['2027-01'] },
} as unknown as PlanFactPageProps;
const render = (data: Partial<PlanFactPageProps> = {}, brief = false): string => renderToStaticMarkup(createElement(PlanFactTable, {
    data: { ...base, ...data }, rows: [{ row, hasChildren: false, collapsed: false }], brief, onToggle: () => undefined,
}));
/** Ячеек в строках тела: столько же, сколько столбцов. */
const widths = (html: string): number[] => (html.split('<tbody>')[1] ?? '').split('</tr>').slice(0, -1).map((line) => (line.match(/<td/g) ?? []).length);
const columns = (html: string): number => (html.match(/<col[ /]/g) ?? []).length;

describe('PlanFactTable', () => {
    it('колонками: показатели месяца, итог и план года', () => {
        const html = render();
        expect(widths(html)).toEqual([9]);
        expect(columns(html)).toBe(9);
        expect(html).toContain('report-closing');
        expect(html).toContain('href="/report"');
        expect(html).toContain('budget-highlight');
        expect(html).toContain('хуже плана');
    });

    it('строками: три строки статьи, итог не закреплён — закреплённые строки легли бы друг на друга', () => {
        const html = render({ layout: 'rows' });
        expect(widths(html)).toEqual([7, 7, 7]);
        expect(columns(html)).toBe(7);
        expect(html).toContain('report-result');
        expect(html).not.toContain('report-closing');
    });

    it('итоги на узком экране: только отклонение и процент', () => {
        for (const layout of ['columns', 'rows'] as const) {
            const html = render({ layout }, true);
            expect(widths(html)).toEqual([3]);
            expect(columns(html)).toBe(3);
            expect(html).not.toContain('План года');
            expect(html).toContain('Чистая прибыль');
        }
    });

    it('без закрытых месяцев и с одним показателем — одна строка шапки', () => {
        const html = render({ ytd: null, show: 'fact' });
        expect(widths(html)).toEqual([3]);
        expect((html.split('</thead>')[0].match(/<tr/g) ?? [])).toHaveLength(1);
    });
});
