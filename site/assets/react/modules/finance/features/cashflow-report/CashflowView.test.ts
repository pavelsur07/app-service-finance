import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it } from 'vitest';
import { CashflowView } from './CashflowView';

function render(...currencies: string[]): string {
    return renderToStaticMarkup(createElement(CashflowView, {
        query: { from: '2026-01-01', to: '2026-01-31', group: 'month' },
        projects: [], centers: [], rubSwitch: false, resetUrl: null, importUrl: '/import',
        periods: ['01.2026'], expanded: new Set<string>(), toggle: () => undefined,
        tables: currencies.map(currency => ({
            currency,
            rows: [
                { label: 'Переводы и конвертации', cells: [] },
                { label: 'Курсовая разница', cells: [{ value: '-3.50', href: null }] },
                { label: 'Сальдо на конец', strong: true, cells: [{ value: '10.00', href: null }] },
            ],
        })),
    }));
}

it('показывает валюту в заголовке, кроме единственной таблицы RUB', () => {
    expect(render('RUB')).not.toContain('card-header');
    expect(render('USD')).toContain('Движение денежных средств · USD');
    expect(render('RUB', 'USD').match(/card-header/g)).toHaveLength(2);
});

it('отличает курсовую разницу от итогов и сохраняет знак', () => {
    const markup = render('RUB');
    expect(markup.match(/fw-bold/g)).toHaveLength(1);
    expect(markup).toContain('−3');
});

it('при отсутствии данных предлагает импорт', () => {
    expect(render()).toContain('href="/import"');
});

it('закрепляет итог каждой валюты и оставляет отдельные ячейки периодов для подсветки', () => {
    const markup = render('RUB', 'USD');
    expect(markup.match(/report-closing/g)).toHaveLength(2);
    expect(markup.match(/Изменить ширину столбца/g)).toHaveLength(2);
    expect(markup).not.toContain('table-responsive');
    expect(markup).not.toContain('colSpan');
});

it('оформляет валюты раздельно, сохраняет название таблицы и итог', () => {
    const html = render('RUB', 'USD');
    expect(html.match(/class="report-grid"/g)).toHaveLength(2);
    expect(html).toContain('aria-label="ДДС USD"');
    expect(html).toContain('Статья ДДС · USD');
    expect(html.match(/report-closing/g)).toHaveLength(2);
});
