import { createElement as h } from 'react';
import { renderToStaticMarkup as render } from 'react-dom/server';
import { expect, it } from 'vitest';
import { EmptyHint, EmptyState, LoadingState } from './EmptyState';
import { FieldError } from './FieldError';

it('сохраняет порядок заголовка, подсказок и действия без лишних обёрток', () => {
    const html = render(h(EmptyState, { title: 'Нет записей', hint: 'Уточните даты' },
        h(EmptyHint, null, 'Доступно ', 0), h('a', { href: '/' }, 'Сбросить')));
    expect(html).toBe('<div class="vf-ops-empty"><div class="vf-ops-empty__title">Нет записей</div>' +
        '<div class="vf-ops-empty__hint">Уточните даты</div><div class="vf-ops-empty__hint">Доступно 0</div>' +
        '<a href="/">Сбросить</a></div>');
});

it('короткое сообщение остаётся абзацем без пустого заголовка', () => {
    expect(render(h(EmptyState, { as: 'p' }, 'Нет записей'))).toBe('<p class="vf-ops-empty">Нет записей</p>');
});

it('озвучивает загрузку', () => {
    expect(render(h(LoadingState))).toBe('<div class="vf-ops-empty" role="status">Загрузка…</div>');
});

it('сохраняет id для aria-describedby, озвучивает только явно указанные ошибки', () => {
    expect(render(h(FieldError, { id: 'amount-error', role: 'alert', children: 'Сумма < 0' })))
        .toBe('<div class="invalid-feedback d-block" id="amount-error" role="alert">Сумма &lt; 0</div>');
    expect(render(h(FieldError, null, 'Ошибка'))).toBe('<div class="invalid-feedback d-block">Ошибка</div>');
});

it('сохраняет локальные отступы сообщения об ошибке', () => {
    expect(render(h(FieldError, { className: 'mt-0', children: 'Ошибка' })))
        .toBe('<div class="invalid-feedback d-block mt-0">Ошибка</div>');
});
