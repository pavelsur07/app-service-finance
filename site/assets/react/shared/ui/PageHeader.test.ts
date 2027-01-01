import { createElement as h } from 'react';
import { renderToStaticMarkup as render } from 'react-dom/server';
import { expect, it } from 'vitest';
import { PageHeader } from './PageHeader';

it('показывает путь с текущей страницей и не меняет обёртку действий', () => {
    const html = render(h(PageHeader, {
        breadcrumbs: ['Деньги', h('a', { href: '/cash' }, 'Операции'), 'Разнести'],
        title: 'Разнести операции',
        lead: 'Выберите операции',
    }, h('div', { className: 'btn-list d-print-none' }, 'Создать')));
    expect(html).toBe('<div class="vf-ops-head"><div class="vf-ops-head__title"><nav aria-label="Путь">' +
        '<ol class="breadcrumb"><li class="breadcrumb-item">Деньги</li>' +
        '<li class="breadcrumb-item"><a href="/cash">Операции</a></li>' +
        '<li class="breadcrumb-item active" aria-current="page">Разнести</li></ol></nav>' +
        '<h1>Разнести операции</h1><p class="vf-ops-head__lead">Выберите операции</p></div>' +
        '<div class="btn-list d-print-none">Создать</div></div>');
});

it('не вставляет пустое описание и сохраняет перенос длинных названий', () => {
    const props = { title: 'Карточка', breadcrumbs: ['Сделки', 'Карточка'] };
    expect(render(h(PageHeader, props))).not.toContain('<p');
    expect(render(h(PageHeader, { ...props, lead: 'А&Б', breakLead: true })))
        .toContain('<p class="vf-ops-head__lead text-break">А&amp;Б</p>');
});
