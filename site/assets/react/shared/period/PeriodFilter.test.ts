import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { PeriodFilter } from './PeriodFilter';

describe('PeriodFilter', () => {
    it('по умолчанию показывает одну кнопку и скрывает пресеты до открытия', () => {
        const html = renderToStaticMarkup(createElement(PeriodFilter, {
            from: '2026-10-01', to: '2026-10-31', onChange: () => undefined,
        }));
        expect(html.match(/<button\b/g)).toHaveLength(1);
        expect(html).toContain('aria-haspopup="dialog"');
    });

    it('показывает подпись переданного сервером пресета', () => {
        const html = renderToStaticMarkup(createElement(PeriodFilter, {
            from: '2026-11-01', to: '2026-11-30', onChange: () => undefined,
            presets: [{ label: 'Текущий месяц', from: '2026-11-01', to: '2026-11-30' }],
        }));
        expect(html).toContain('Текущий месяц');
    });
});
