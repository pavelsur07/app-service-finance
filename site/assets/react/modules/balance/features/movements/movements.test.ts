import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { Movements, MovementsRow, MovementsUrl, Turnover } from './movements.types';
import { foundRows, sections, shownNodes } from './movementsTree';
import { movementsUrl, readUrl, reportTab, toSearch } from './movementsUrl';
import { MovementsView } from './MovementsView';

const turn = (opening: string, increase = '0', decrease = '0', closing = opening): Turnover => ({ opening, increase, decrease, closing });
const group = (id: string, parentId: string | null, name: string, amounts = turn('0')): MovementsRow => ({ id, kind: 'group', parentId, name, type: 'asset', articleName: null, archived: false, amounts });
const account = (id: string, parentId: string | null, name: string, amounts: Turnover, over: Partial<MovementsRow> = {}): MovementsRow => ({ ...group(id, parentId, name, amounts), kind: 'account', articleName: name, ...over });

const rows = [
    group('g1', null, 'Оборотные активы', turn('300', '50', '50', '300')),
    group('g2', 'g1', 'Деньги', turn('100', '50', '50', '100')),
    account('a1', 'g2', 'Касса', turn('100', '50', '50', '100'), { articleName: 'Наличные' }),
    group('g3', 'g1', 'Запасы', turn('200')),
    account('a2', 'g3', 'Склад учёта', turn('200'), { archived: true }),
    account('p1', null, 'Капитал', turn('300'), { type: 'passive' }),
];
const base: Movements = {
    today: '2026-12-31', from: '2026-12-01', to: '2026-12-31', effectiveFrom: '2026-12-01', currency: 'RUB', digits: 2, initialized: true, startDate: '2026-01-01', started: true, canManage: true,
    asset: turn('300', '50', '50', '300'), passive: turn('300'), difference: '0', drafts: 0, rows,
};
const url: MovementsUrl = { from: '', to: '', q: '', all: false };
const noop = (): void => undefined;
const render = (movements: Partial<Movements> = {}, state: Partial<MovementsUrl> = {}, closed: string[] = []): string =>
    renderToStaticMarkup(createElement(MovementsView, { movements: { ...base, ...movements }, url: { ...url, ...state }, closed, onClosed: noop, onPeriod: noop, onSearch: noop, onAll: noop })).replaceAll('\u00a0', ' ').replaceAll('\u202f', ' ');

describe('дерево движений', () => {
    const ids = (all: boolean, closed: string[] = []): string[][] => sections(base, shownNodes(rows, all), new Set(closed)).map((section) => section.rows.map(({ item }) => item.id));

    it('счета без движений скрыты вместе с опустевшими группами и стороной; равные обороты — движение', () => {
        expect(ids(false)).toEqual([['g1', 'g2', 'a1']]);
        expect(ids(true)).toEqual([['g1', 'g2', 'a1', 'g3', 'a2'], ['p1']]);
    });

    it('свёрнутая группа прячет содержимое', () => expect(ids(true, ['g2'])).toEqual([['g1', 'g2', 'g3', 'a2'], ['p1']]));

    it('итоги прежние, даже когда счета скрыты', () => {
        const [asset] = sections(base, shownNodes(rows, false), new Set());
        expect(asset?.amounts.closing).toBe('300');
        expect(asset?.rows[0]?.item.amounts.closing).toBe('300');
    });

    it('поиск — по счёту и статье, среди всех счетов, без групп', () => {
        const found = (q: string): string[] => foundRows(rows, q).map(({ item }) => item.id);
        expect(found('налич')).toEqual(['a1']);
        expect(found(' СКЛАД учета ')).toEqual(['a2']);
        expect(found('оборотные')).toEqual([]);
    });
});

describe('адрес движений', () => {
    it('читает прежние ссылки и новые параметры', () => {
        expect(readUrl('?from=2026-08-01&to=2026-08-31&page=2&limit=10')).toEqual({ from: '2026-08-01', to: '2026-08-31', q: '', all: false });
        expect(toSearch(readUrl('?all=1&q=касса&from=2026-08-01'))).toBe(`?from=2026-08-01&q=${encodeURIComponent('касса')}&all=1`);
        expect(toSearch(readUrl('?all=0'))).toBe('');
    });

    it('поиск и показ всех счетов не уходят на сервер, неверная дата уходит как есть', () => expect(movementsUrl(readUrl('?from=2026-02-30&q=a&all=1'))).toBe('/api/balance/movements?from=2026-02-30'));

    it('вкладка «Баланс» сравнивает с днём перед началом', () => expect(reportTab({ from: '2026-01-01', to: '2026-01-31' })).toBe('?date=2026-01-31&compare=2025-12-31'));
});

describe('MovementsView', () => {
    it('суммы до копейки, ссылки на карточку, подпись статьи', () => {
        const html = render();
        expect(html).toContain('href="/balance/accounts/a1/card?from=2026-12-01&amp;to=2026-12-31&amp;direction=increase" title="Показать увеличения">+0,50</a>');
        expect(html).toContain('>−0,50</a>');
        expect(html).toContain('+0,50 / −0,50');
        expect(html).toContain('Наличные');
        expect(html).toContain('без изменений за период');
        expect(html).toContain('Без движений: 2 счёта');
        expect(render({}, { all: true })).toMatch(/В архиве.*без движений.*Показаны все счета/s);
    });

    it('расхождение — красным и до копейки', () => expect(render({ difference: '40' })).toMatch(/is-bad.*Расхождение<\/dt><dd>0,40 ₽.*Актив больше пассива/s));

    it('пустые состояния различаются', () => {
        const still = rows.filter(({ id }) => id !== 'a1');
        expect(render({ rows: still })).toMatch(/За период движений нет.*Показать все счета/s);
        expect(render({}, { q: 'нет такого' })).toMatch(/Счета не найдены.*Сбросить поиск/s);
        expect(render({ started: false, effectiveFrom: null, rows: [] })).toMatch(/В этом периоде учёт ещё не вёлся.*Он ведётся с 01.01.2026.*Показать с начала учёта/s);
        expect(render({ initialized: false })).toContain('Настроить учёт');
        expect(render({ initialized: false, canManage: false })).not.toContain('Настроить учёт');
    });

    it('начало раньше учёта — подсказка с фактической датой', () => {
        expect(render()).not.toContain('Учёт ведётся с');
        expect(render({ from: '2025-10-01', effectiveFrom: '2026-01-01' })).toMatch(/Учёт ведётся с 01.01.2026, поэтому остатки на начало показаны на эту дату.*На 01.01.2026, ₽/s);
    });
});
