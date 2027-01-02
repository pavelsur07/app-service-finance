import { describe, expect, it } from 'vitest';
import type { CashAccount, CashRule } from './cash.types';
import type { RuleEdits } from './rulesModel';
import { accountsFor, changedMeanwhile, countOf, CREATE, keepEdits, presetRows, takenMoney, toChanges, visibleRules, withEdit, withoutSaved } from './rulesModel';

const rule = (key: string, over: Partial<CashRule> = {}): CashRule => ({
    key, section: 'out', parent: null, name: key, accountId: null, origin: 'none', operations: 0, unavailable: null, options: [], hint: false, suggested: null, marketplaces: false, create: false, ...over,
});
const account = (id: string, over: Partial<CashAccount> = {}): CashAccount => ({ id, name: id, article: '', articlePath: [], code: id, side: 'asset', use: 'counter', marketplace: false, ...over });
const to = (account: string | null): { from: null; to: string | null } => ({ from: null, to: account });
const bank = rule('money:1', { section: 'money', accountId: 'm1' });
const till = rule('money:2', { section: 'money', create: true });

describe('правила: несохранённые правки', () => {
    it('возврат к сохранённому снимает правку', () => {
        const edits = withEdit({}, bank, 'm2');
        expect(toChanges(edits)).toEqual([{ key: 'money:1', accountId: 'm2' }]);
        expect(withEdit(edits, bank, 'm1')).toEqual({});
        expect(withEdit({}, bank, null)).toEqual({ 'money:1': { from: 'm1', to: null } });
    });

    it('после перечитывания остаются только действующие правки', () => {
        const edits = { 'money:1': to('m2'), 'money:2': to(CREATE), gone: to('x') };
        expect(keepEdits(edits, [{ ...bank, accountId: 'm2' }, till])).toEqual({ 'money:2': to(CREATE) });
    });

    it('чужое изменение той же строки не скрыто черновиком', () => {
        const edits = withEdit({}, bank, 'm2');
        const fresh = { ...bank, accountId: 'm3' };
        const kept = keepEdits(edits, [fresh]);
        expect([changedMeanwhile(bank, edits), changedMeanwhile(fresh, kept), changedMeanwhile(till, kept)]).toEqual([false, true, false]);
        expect(changedMeanwhile(fresh, withEdit(kept, fresh, 'm4'))).toBe(false);
    });

    it('правка, сделанная после отправки, переживает сохранение', () => {
        const sent = { a: to('x'), b: to('y') };
        expect(withoutSaved({ ...sent, b: to('z'), c: to('w') }, sent)).toEqual({ b: to('z'), c: to('w') });
    });
});

describe('правила: доступные счета', () => {
    it('занятый денежный счёт не предлагается другому, освобождённый — предлагается', () => {
        const accounts = [account('m1', { use: 'money' }), account('m2', { use: 'money' }), account('c')];
        const names = (edits: RuleEdits): string[] => accountsFor(till, [bank, till], accounts, edits).map(({ id }) => id);
        expect(names({})).toEqual(['m2']);
        expect(names({ 'money:1': to(null) })).toEqual(['m1', 'm2']);
        expect(names({ 'money:1': to('m2') })).toEqual(['m1']);
        expect([...takenMoney([bank, till], { 'money:2': to(CREATE) }, 'money:1')]).toEqual([]);
    });

    it('счёт площадки — только исключению', () => {
        const accounts = [account('wb', { marketplace: true }), account('c')];
        expect(accountsFor(rule('category:in:1'), [], accounts, {}).map(({ id }) => id)).toEqual(['c']);
        expect(accountsFor(rule('party:1', { parent: 'category:in:1' }), [], accounts, {}).map(({ id }) => id)).toEqual(['wb', 'c']);
    });
});

describe('правила: отбор', () => {
    const rows = [rule('a', { name: 'Аренда', accountId: 'c' }), rule('b', { name: 'Поставщики' }), rule('e', { name: 'ООО «Берёза»', parent: 'b', accountId: 'c' })];
    const accounts = [account('c', { name: 'Кредиторы' })];

    it('исключение показывает и свою статью', () => {
        expect(visibleRules(rows, accounts, {}, 'exceptions', '').map(({ key }) => key)).toEqual(['b', 'e']);
        expect(visibleRules(rows, accounts, {}, 'all', 'береза').map(({ key }) => key)).toEqual(['b', 'e']);
        expect(visibleRules(rows, accounts, {}, 'all', 'кредиторы').map(({ key }) => key)).toEqual(['a', 'b', 'e']);
        expect(visibleRules(rows, accounts, {}, 'all', 'нет такого')).toEqual([]);
    });

    it('изменённая строка не исчезает из отбора', () => {
        expect(visibleRules(rows, accounts, { b: to('c') }, 'none', '').map(({ key }) => key)).toEqual(['b']);
        expect(visibleRules(rows, accounts, { a: to(null) }, 'exceptions', 'береза').map(({ key }) => key)).toEqual(['a', 'b', 'e']);
    });

    it('счётчики учитывают правки', () => {
        expect([countOf(rows, 'all', {}), countOf(rows, 'none', {}), countOf(rows, 'none', { a: to(null), b: to('c') }), countOf(rows, 'exceptions', {})]).toEqual([3, 1, 1, 1]);
    });
});

it('шаблон предлагает один вариант статьи и связь денежного счёта, без площадок и занятых строк', () => {
    const rows = [
        rule('one', { options: ['x'] }), rule('two', { options: ['x', 'y'] }), rule('payouts', { options: ['x'], marketplaces: true }), rule('saved', { options: ['x'], accountId: 'x' }),
        rule('owner', { options: ['x', 'y'], suggested: 'y' }), { ...till, suggested: 'm2' }, rule('off', { options: ['x'], unavailable: 'category' }),
    ];
    expect(presetRows(rows).map(({ rule: { key }, accountId }) => [key, accountId])).toEqual([['one', 'x'], ['owner', 'y'], ['money:2', 'm2']]);
});
