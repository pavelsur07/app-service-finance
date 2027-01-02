import { describe, expect, it } from 'vitest';
import type { CashAccount, CashGroup } from './cash.types';
import { affectedAmount, assignedText, chosenAccount, effectText, optionsText, replaceText, scopeHint, scopeLabel, scopeOf, scopesOf, selectedOf } from './reviewModel';

const money = { digits: 2, symbol: '₽' };
const account = (over: Partial<CashAccount> = {}): CashAccount => ({ id: 'a', name: 'Поставщики', article: 'Кредиторка', articlePath: [], code: 'A', side: 'passive', use: 'counter', marketplace: false, ...over });
const operation = (id: string, amount: string): CashGroup['operations'][number] => ({ id, amount, date: '2026-12-01', account: 'Касса', description: '', closed: false });
const group = (over: Partial<CashGroup> = {}): CashGroup => ({
    id: 'g', inflow: false, categoryId: 'c', category: 'Поставщики', partyId: 'p', party: 'ООО', count: 2, amount: '3000', articleCount: 5, articleAmount: '10000',
    broken: null, suggested: null, options: [], hint: false, operations: [operation('1', '1000'), operation('2', '2000')], ...over,
});
const plain = (text: string): string => text.replaceAll('\u00a0', ' ');

describe('разбор: охват', () => {
    it('без статьи — только операциям, без контрагента — без исключения, площадка — не всей статье', () => {
        expect(scopesOf(group(), account())).toEqual(['operation', 'party', 'category']);
        expect(scopesOf(group({ partyId: null }), null)).toEqual(['operation', 'category']);
        expect(scopesOf(group({ categoryId: null }), account())).toEqual(['operation']);
        expect(scopesOf(group(), account({ marketplace: true }))).toEqual(['operation', 'party']);
    });

    it('по умолчанию — операции, недоступное назначение — на его уровне', () => {
        expect(scopeOf(group(), {}, null)).toBe('operation');
        expect(scopeOf(group({ broken: 'category' }), {}, null)).toBe('category');
        expect(scopeOf(group({ broken: 'category' }), { scope: 'party' }, null)).toBe('party');
        expect(scopeOf(group(), { scope: 'category' }, account({ marketplace: true }))).toBe('operation');
    });

    it('подписи охвата называют число операций и других контрагентов', () => {
        expect(scopeLabel(group(), 'operation', 1)).toBe('Только эти операции: 1');
        expect(scopeLabel(group({ count: 1 }), 'operation', 1)).toBe('Только эта операция');
        expect(scopeLabel(group(), 'category', 2)).toBe('Вся статья: 5 и новые');
        expect(plain(scopeHint(group(), 'category', account(), money))).toBe('Создаст правило для статьи. Затронет ещё 3 операции других контрагентов на 70,00 ₽');
        expect(scopeHint(group({ articleCount: 2 }), 'category', account(), money)).toBe('Создаст правило для статьи');
        expect(scopeHint(group(), 'operation', account({ marketplace: true }), money)).toContain('на всю статью недоступно');
    });
});

describe('разбор: замена действующего правила', () => {
    const accounts = [account(), account({ id: 'x', name: 'Авансы' })];
    const rules = [{ key: 'category:out:c', accountId: 'x', operations: 7, amount: '5000' }, { key: 'party:p:out:c', accountId: 'x', operations: 0, amount: '0' }];
    const text = (scope: Parameters<typeof replaceText>[1], chosen: CashAccount | null = accounts[0] ?? null, row = group()): string | null => replaceText(row, scope, chosen, rules, accounts, money);

    it('называет прежний счёт, число операций и сумму', () => {
        expect(plain(text('category') ?? '')).toBe('Заменит действующее правило: счёт «Авансы». Сейчас по нему идут 7 операций на 50,00 ₽, их документы «Сверка» предложит заменить.');
        expect(text('party')).toBe('Заменит действующее правило: счёт «Авансы».');
    });

    it('молчит, когда заменять нечего', () => {
        expect([text('operation'), text('category', accounts[1]), text('category', null), text('category', accounts[0], group({ inflow: true }))]).toEqual([null, null, null, null]);
    });
});

describe('разбор: счёт и сумма', () => {
    it('заранее выбран только предложенный счёт', () => {
        expect(chosenAccount(group({ options: ['a'] }), {})).toBeNull();
        expect(chosenAccount(group({ suggested: 's' }), {})).toBe('s');
        expect(chosenAccount(group({ suggested: 's' }), { accountId: 'a' })).toBe('a');
    });

    it('сумма зависит от охвата и снятых операций', () => {
        const choice = { off: ['1'] };
        expect(selectedOf(group(), choice).map(({ id }) => id)).toEqual(['2']);
        expect([affectedAmount(group(), 'operation', choice), affectedAmount(group(), 'party', choice), affectedAmount(group(), 'category', choice)]).toEqual([2000n, 3000n, 10000n]);
    });

    it.each([
        [false, 'asset', 'вырастет'],
        [false, 'passive', 'уменьшится'],
        [true, 'asset', 'уменьшится'],
        [true, 'passive', 'вырастет'],
    ] as const)('поступление %s, %s — остаток %s', (inflow, side, verb) => expect(plain(effectText(inflow, account({ side }), 100n, money))).toBe(`Остаток ${verb} на 1,00 ₽`));

    it('подсказка о вариантах шаблона', () => {
        expect([[], ['a'], ['a', 'b'], ['a', 'b', 'c', 'd', 'e']].map((options) => optionsText({ options }))).toEqual(['В шаблоне счёта нет', null, 'По шаблону подходят два счёта — выберите', 'По шаблону подходят 5 счетов — выберите']);
    });

    it('итог не обещает лишнего', () => {
        expect(assignedText('Касса', { enabled: true, queued: 2, past: 1 })).toBe('3 операции: назначен счёт «Касса». В очереди: 2. Прошлых операций: 1 — передайте их в «Сверке».');
        expect(assignedText('Касса', { enabled: false, queued: 0, past: 1 })).toContain('после включения автопроведения');
        expect(assignedText('Касса', { enabled: true, queued: 0, past: 0 })).toBe('Назначен счёт «Касса».');
    });
});
