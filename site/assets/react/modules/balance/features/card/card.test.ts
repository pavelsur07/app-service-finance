import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { Card, CardKind, CardMove } from './card.types';
import { counterpartsText } from './CardTable';
import { apiUrl, readAccountUrl, readArticleUrl, toSearch } from './cardUrl';
import { CardView } from './CardView';

const move: CardMove = { id: 'l1', documentId: 'd1', number: '45', kind: 'operation', date: '2026-12-28', reason: 'Оплата поставщику', original: null, fromCash: true, fromAccrual: false, account: 'Касса', counterparts: ['Поставщики'], moreCounterparts: 0, change: '-150000', balance: '50000' };
const amounts = { opening: '200000', increase: '0', decrease: '150000', closing: '50000' };
const base: Card = {
    today: '2026-12-31', from: '2026-12-01', to: '2026-12-31', effectiveFrom: '2026-12-01', currency: 'RUB', digits: 2, initialized: true, startDate: '2026-01-01', started: true, canManage: true,
    amounts, accounts: [{ id: 'a1', name: 'Касса', archived: false, amounts }, { id: 'a2', name: 'Сейф', archived: true, amounts: { opening: '0', increase: '0', decrease: '0', closing: '0' } }],
    moves: 1, counts: { all: 1, increase: 0, decrease: 1 }, total: 1, found: '-150000', page: 1, perPage: 50, rows: [move],
};
const noop = (): void => undefined;
const render = (search = '', over: Partial<Card> = {}, kind: CardKind = 'accounts'): string =>
    renderToStaticMarkup(createElement(CardView, { kind, card: { ...base, ...over }, url: (kind === 'accounts' ? readAccountUrl : readArticleUrl)(search), onPeriod: noop, onView: noop, onFilters: noop, onReset: noop, pageHref: () => '#', onPage: noop })).replaceAll('\u00a0', ' ').replaceAll('\u202f', ' ');

describe('адрес карточки', () => {
    it('читает прежние ссылки и все фильтры', () => {
        expect(readArticleUrl('?from=2026-08-01&to=2026-08-31&page=2&limit=10')).toEqual({ from: '2026-08-01', to: '2026-08-31', view: '', filters: { search: '', direction: '', account_id: '' }, page: 2 });
        expect(toSearch(readArticleUrl('?direction=increase&search=45&account_id=a&view=accounts&page=3'))).toBe('?search=45&direction=increase&account_id=a&page=3&view=accounts');
        expect(toSearch(readArticleUrl('?direction=up&view=x&page=-1'))).toBe('');
    });

    it('у счёта нет вида и отбора по счёту', () => expect(toSearch(readAccountUrl('?account_id=a&view=accounts&direction=decrease'))).toBe('?direction=decrease'));

    it('вид на сервер не уходит', () => expect(apiUrl({ kind: 'articles', id: 'x' }, readArticleUrl('?view=accounts&page=2'))).toBe('/api/balance/articles/x/card?page=2'));
});

describe('CardView', () => {
    it('полоса, знак изменения и остаток на начало', () => {
        const html = render();
        expect(html).toContain('−1 500,00 ₽');
        expect(html).toContain('<td class="vf-cd-c-sum">−1 500,00</td>');
        expect(html).toContain('Операция · из ДДС');
        expect(html).toContain('>1 движение<');
        expect(html).toContain('Остаток на начало 01.12.2026');
        expect(html).not.toContain('Счета статьи');
    });

    it('при отборе — «Найдено» и без остатка на начало', () => {
        const html = render('?direction=decrease');
        expect(html).toContain('Найдено: 1 движение на −1 500,00 ₽');
        expect(html).not.toContain('Остаток на начало');
        expect(render('?search=нет', { total: 0, rows: [] })).toMatch(/Движения не найдены.*Сбросить/s);
    });

    it('остаток на начало — только на последней странице', () => {
        expect(render('', { total: 60, page: 1 })).not.toContain('Остаток на начало');
        expect(render('?page=2', { total: 60, page: 2 })).toContain('Остаток на начало');
    });

    it('статья: счёт строки, переключатель и список счетов', () => {
        expect(render('', {}, 'articles')).toMatch(/Счета статьи.*vf-cd-c-acc">Касса/s);
        expect(render('?view=accounts', {}, 'articles')).toMatch(/href="\/balance\/accounts\/a1\/card\?from=2026-12-01&amp;to=2026-12-31">Касса.*Сейф.*В архиве/s);
    });

    it('без движений предлагает год, если показан не он', () => {
        expect(render('', { moves: 0, total: 0, rows: [] })).toMatch(/За период движений нет.*Остаток не менялся.*Показать с начала года/s);
        expect(render('', { moves: 0, total: 0, rows: [], from: '2026-01-01' })).not.toContain('Показать с начала года');
    });

    it('вторая сторона — до двух названий', () => {
        expect(counterpartsText({ counterparts: ['А', 'Б'], moreCounterparts: 2 })).toBe('А, Б и ещё 2');
        expect(counterpartsText({ counterparts: [], moreCounterparts: 0 })).toBe('—');
    });
});
