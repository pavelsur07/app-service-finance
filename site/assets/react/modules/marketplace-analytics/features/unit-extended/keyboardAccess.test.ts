import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import CostsBreakdown from './CostsBreakdown';
import TagSummaryTable from './TagSummaryTable';
import type { TagSummaryRow } from './unitExtended.types';

const row = { tagId: 't1', name: 'Хит', listingsCount: 1, revenue: 777123, quantity: 1 } as unknown as TagSummaryRow;
const summary = (isLoading: boolean): string =>
    renderToStaticMarkup(createElement(TagSummaryTable, { rows: [{ ...row, marginPercent: null }], isLoading }));

describe('CostsBreakdown', () => {
    it('группа раскрывается кнопкой с состоянием', () => {
        const html = renderToStaticMarkup(createElement(CostsBreakdown, {
            title: 'Затраты',
            groups: [{ serviceGroup: 'Логистика', costsAmount: 1, stornoAmount: 0, netAmount: 1, categories: [] }],
        }));

        expect(html).toMatch(/<button[^>]*aria-expanded="false"[^>]*>.*Логистика<\/button>/);
    });
});

describe('TagSummaryTable', () => {
    it('заголовки — кнопки', () => {
        expect(summary(false)).toMatch(/<th[^>]*aria-sort="descending"[^>]*><button/);
    });

    it('пока грузится новый отбор, прежних сумм нет', () => {
        expect(summary(false)).toContain('Хит');
        expect(summary(true)).not.toContain('Хит');
        expect(summary(true)).toContain('Загрузка');
    });
});
