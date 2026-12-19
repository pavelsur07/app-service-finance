import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it } from 'vitest';
import { BalanceDynamicsWidget } from './BalanceDynamicsWidget';

it('показывает один выпадающий фильтр 30/60/90 дней', () => {
    const html = renderToStaticMarkup(createElement(BalanceDynamicsWidget, { endpoint: '/balance', currency: 'RUB' }));
    expect(html).toContain('aria-haspopup="dialog"');
    expect(html).toContain('30 дней');
    expect(html).not.toContain('60 дн.');
});
