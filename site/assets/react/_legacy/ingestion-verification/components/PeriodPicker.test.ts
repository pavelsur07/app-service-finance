import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import PeriodPicker from './PeriodPicker';

describe('PeriodPicker', () => {
    it('использует кнопку общего фильтра для произвольных дат', () => {
        const html = renderToStaticMarkup(createElement(PeriodPicker, {
            mode: 'date-range', value: { from: '2026-01-01', to: '2026-01-31' }, onChange: () => undefined,
        }));
        expect(html).toContain('aria-haspopup="dialog"');
    });
    it('использует кнопку общего фильтра для отчётного месяца', () => {
        const html = renderToStaticMarkup(createElement(PeriodPicker, {
            mode: 'month', value: { year: 2026, month: 1 }, onChange: () => undefined,
        }));
        expect(html).toContain('aria-haspopup="dialog"');
        expect(html).toMatch(/январь 2026|Этот месяц/);
    });
});
