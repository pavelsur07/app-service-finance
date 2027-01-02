import { describe, expect, it } from 'vitest';
import type { Direction, DocAccount, DocumentPageProps } from './document.types';
import { balanceAfter, balanceOf, checksOf, dateProblem, errorsOf, fillOf, initialForm, isChanged, negativeLines, storedForm, toRequest } from './documentForm';
import type { DocumentForm, Line, Rules } from './documentForm';

const account = (id: string, side: DocAccount['side'], balance = '0', allowNegative = false): DocAccount => ({ id, name: id, code: id.toUpperCase(), article: 'Статья', side, balance, allowNegative, archived: false });
const rules: Rules = {
    accounts: new Map([account('bank', 'asset', '10000'), account('goods', 'asset'), account('loan', 'passive', '5000'), account('profit', 'passive', '0', true)].map((item) => [item.id, item])),
    today: '2026-12-31',
    startDate: '2026-01-01',
    closedMonths: new Set(['2026-10', '2026-11']),
    digits: 2,
    symbol: '₽',
};
const line = (accountId: string, direction: Direction, sum: string): Line => ({ key: `${accountId}-${sum}`, accountId, direction, sum });
const form = (lines: Line[], rest: Partial<DocumentForm> = {}): DocumentForm => ({ kind: 'operation', date: '2026-12-30', reason: 'Накладная', lines, ...rest });
const equal = [line('bank', 'decrease', '50'), line('loan', 'decrease', '50')];

describe('равенство', () => {
    it('считает стороны по заполненным строкам без потери точности', () => {
        const state = balanceOf(form([line('bank', 'increase', '90 071 992 547 409,93'), line('goods', 'decrease', '0,01'), line('loan', 'increase', '0,02'), line('', 'increase', ''), line('', 'increase', '5')]), rules);
        expect([state.asset, state.passive, state.difference]).toEqual([9007199254740992n, 2n, 9007199254740990n]);
        expect([state.started.length, state.filled.length]).toEqual([4, 3]);
    });

    it.each([
        ['bank', 'increase', 'goods', 'decrease'],
        ['bank', 'decrease', 'goods', 'increase'],
        ['bank', 'increase', 'loan', 'increase'],
        ['bank', 'decrease', 'loan', 'decrease'],
        ['loan', 'increase', 'bank', 'increase'],
        ['loan', 'decrease', 'bank', 'decrease'],
        ['loan', 'increase', 'profit', 'decrease'],
        ['loan', 'decrease', 'profit', 'increase'],
    ] as const)('подставляет разницу: %s %s → %s %s', (from, direction, to, expected) => {
        const lines = [line(from, direction, '1 500,50'), line(to, 'increase', '')];
        const fill = fillOf(form(lines), rules);
        expect([fill?.line.accountId, fill?.direction, fill?.sum]).toEqual([to, expected, '1\u00a0500,50']);
        const filled = lines.map((item) => (item === fill?.line ? { ...item, direction: fill.direction, sum: fill.sum } : item));
        expect(balanceOf(form(filled), rules).difference).toBe(0n);
    });

    it('не предлагает подстановку без разницы, свободной строки и для закреплённого счёта', () => {
        expect(fillOf(form([...equal, line('goods', 'increase', '')]), rules)).toBeNull();
        expect(fillOf(form([line('bank', 'increase', '1')]), rules)).toBeNull();
        expect(fillOf(form([line('bank', 'increase', '1'), line('goods', 'increase', '')]), rules, 'goods')).toBeNull();
    });
});

describe('остаток после', () => {
    it('считает от текущего остатка, у начальных — от нуля', () => {
        const row = line('bank', 'decrease', '60');
        expect(balanceAfter(form([row]), row, rules)).toBe(4000n);
        expect(balanceAfter(form([row], { kind: 'opening' }), row, rules)).toBe(-6000n);
        expect(balanceAfter(form([line('bank', 'increase', '')]), line('bank', 'increase', ''), rules)).toBeNull();
    });

    it('минус только предупреждает и не считается у счетов с разрешением', () => {
        const state = form([line('bank', 'decrease', '200'), line('profit', 'decrease', '200')]);
        expect(negativeLines(state, rules).map((item) => item.accountId)).toEqual(['bank']);
        expect(errorsOf(state, rules, 'post').summary).toEqual([]);
        expect(checksOf(state, rules, 'none')[4]).toEqual({ state: 'bad', title: 'Остаток уходит в минус', hint: 'bank: −100\u00a0₽' });
    });
});

describe('проверки', () => {
    it('проверяет дату по сегодняшнему дню, началу учёта и закрытым месяцам', () => {
        const at = (date: string): string | null => dateProblem(form([], { date }), rules);
        expect(at('2026-12-31')).toBeNull();
        expect(at('')).toBe('Укажите дату.');
        expect(at('2027-01-01')).toBe('Дата не может быть позже сегодняшней.');
        expect(at('2025-12-31')).toBe('Учёт начат 01.01.2026 — выберите дату не раньше.');
        expect(at('2026-10-14')).toBe('Период закрыт. Выберите дату в открытом периоде — с 01.12.2026.');
        expect(dateProblem(form([], { date: '2026-12-01' }), { ...rules, closedMonths: new Set(['2026-12']) })).toBe('Период закрыт. Выберите дату в открытом периоде.');
    });

    it('готовый документ проходит все пункты', () => {
        expect(checksOf(form(equal), rules, 'none').map((item) => item.state)).toEqual(['ok', 'ok', 'ok', 'ok', 'ok']);
        expect(errorsOf(form(equal), rules, 'post').summary).toEqual([]);
    });

    it('новый документ не краснеет до попытки провести', () => {
        const empty = form([line('', 'increase', '')], { reason: '' });
        expect(checksOf(empty, rules, 'none').map((item) => item.state)).toEqual(['ok', 'idle', 'idle', 'idle', 'idle']);
        expect(errorsOf(empty, rules, 'none')).toEqual({ summary: [], date: null, reason: null, lines: {} });
        const errors = errorsOf(empty, rules, 'post');
        expect(errors.summary).toEqual(['Основание: не указано.', 'Строки: заполните минимум два счёта.']);
        expect(Object.values(errors.lines)).toEqual([{ account: 'Выберите счёт.', sum: 'Укажите сумму.' }]);
    });

    it('черновику мешает только начатая незаполненная строка и пустая дата', () => {
        expect(errorsOf(form([line('', 'increase', '')], { reason: '', date: '2027-05-01' }), rules, 'draft').summary).toEqual([]);
        expect(errorsOf(form([line('bank', 'increase', '1')]), rules, 'draft').summary).toEqual([]);
        expect(errorsOf(form([line('bank', 'increase', '')], { date: '' }), rules, 'draft').summary).toEqual(['Дата: укажите дату.', 'Строки: заполните счёт и сумму в каждой строке.']);
    });

    it('неверную сумму показывает сразу, разницу — при проведении', () => {
        const state = form([line('bank', 'increase', '1,234'), line('goods', 'increase', '5'), line('loan', 'increase', '3')]);
        expect(errorsOf(state, rules, 'none').lines).toEqual({ 'bank-1,234': { sum: 'Сумма больше нуля, знаков после запятой — не больше 2.' } });
        expect(errorsOf(state, rules, 'post').summary).toEqual(['Строки: заполните счёт и сумму в каждой строке.', 'Актив и пассив не равны, разница 2\u00a0₽.']);
    });

    it('начальные остатки проводятся пустыми или с одним счётом', () => {
        const opening = form([], { kind: 'opening', date: '2026-01-01' });
        expect(checksOf(opening, rules, 'post').every((item) => item.state === 'ok')).toBe(true);
        expect(errorsOf(opening, rules, 'post').summary).toEqual([]);
        expect(errorsOf({ ...opening, lines: [line('bank', 'increase', '1')] }, rules, 'post').summary).toEqual(['Актив и пассив не равны, разница 1\u00a0₽.']);
    });
});

describe('форма и запрос', () => {
    const props: DocumentPageProps = {
        csrfToken: 't', today: '2026-12-31', book: { currency: 'RUB', digits: 2, startDate: '2026-01-01', initialized: true }, closedMonths: [], permissions: { manage: true, prepare: true, post: true }, accounts: [], document: null,
    };
    const saved = { id: 'd', number: '5', version: 3, status: 'draft', kind: 'opening', date: '2025-06-01', reason: 'Ввод', requestKey: 'k', lines: [{ accountId: 'bank', direction: 'increase', amount: '150050' }], postedAt: null, postedBy: null, original: null, reversal: null, fromCash: false, cashSource: null, fromAccrual: false, accrualSource: null, target: null } as const;

    it('новый документ: операция сегодня или начальные остатки на начало учёта', () => {
        expect(initialForm(props)).toMatchObject({ kind: 'operation', date: '2026-12-31', lines: [{ accountId: '' }, { accountId: '' }] });
        expect(initialForm({ ...props, book: { ...props.book, initialized: false } })).toMatchObject({ kind: 'opening', date: '2026-01-01', lines: [] });
    });

    it('перенесённое начало учёта — несохранённое изменение черновика начальных остатков', () => {
        const draft = { ...props, document: { ...saved, lines: [...saved.lines] } };
        expect(initialForm(draft).date).toBe('2026-01-01');
        expect(isChanged(initialForm(draft), storedForm(draft), 2)).toBe(true);
    });

    it('пустая строка и запись суммы изменением не считаются', () => {
        const base = form([line('bank', 'increase', '1\u00a0500')]);
        expect(isChanged(form([line('bank', 'increase', '1500,00'), line('', 'decrease', ' ')]), base, 2)).toBe(false);
        expect(isChanged(form([line('bank', 'decrease', '1500')]), base, 2)).toBe(true);
    });

    it('отправляет только начатые строки точными суммами', () => {
        expect(toRequest(form([line('bank', 'increase', '90 071 992 547 409,93'), line('', 'increase', '')]), 2, { requestKey: 'k', version: null, post: true, confirmZero: false })).toEqual({
            requestKey: 'k', version: null, post: true, confirmZero: false, kind: 'operation', date: '2026-12-30', reason: 'Накладная', lines: [{ accountId: 'bank', direction: 'increase', amount: '90071992547409.93' }],
        });
    });
});
