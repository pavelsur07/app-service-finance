import { describe, expect, it } from 'vitest';
import { groupIds, readUrl, revealed, selectAccounts, tabCounts, toSearch, totals, treeRows } from './accountsTree';
import type { AccountRow, ArticleRow } from './accounts.types';

const article = (id: string, parentId: string | null, name: string, type: 'asset' | 'passive', kind: 'group' | 'article'): ArticleRow => ({ id, parentId, name, path: name, type, kind, archived: false });
const account = (id: string, articleId: string, balance: string, rest: Partial<AccountRow> = {}): AccountRow => ({ id, articleId, name: id, code: `ACC_${id.toUpperCase()}`, allowNegative: false, archived: false, balance, hasPostings: false, deletable: true, ...rest });

const articles = [
    article('current', null, 'Оборотные активы', 'asset', 'group'),
    article('money', 'current', 'Денежные средства', 'asset', 'group'),
    article('bank', 'money', 'Расчётные счета', 'asset', 'article'),
    article('tax', 'current', 'Налоги к возмещению', 'asset', 'article'),
    article('empty', null, 'Внеоборотные активы', 'asset', 'group'),
    article('fixed', 'empty', 'Основные средства', 'asset', 'article'),
    article('equity', null, 'Капитал', 'passive', 'group'),
    article('capital', 'equity', 'Внесённый капитал', 'passive', 'article'),
];
const accounts = [
    account('main', 'bank', '9007199254740993'),
    account('old', 'bank', '7', { archived: true }),
    account('vat', 'tax', '0'),
    account('owner', 'capital', '9007199254741000'),
];
const rows = (tab: 'active' | 'balance' | 'archive', query = '', open = ['current', 'money', 'equity']) =>
    treeRows(articles, accounts, selectAccounts(articles, accounts, tab, query), new Set(open), query, tab);
const brief = (list: ReturnType<typeof rows>) => list.map((row) => [row.item.id, row.depth, row.childCount, row.item.balance.toString()]);

describe('treeRows', () => {
    it('ставит счета на место конечной статьи и прячет группы без счетов', () => {
        expect(brief(rows('active'))).toEqual([
            ['current', 0, 2, '9007199254741000'],
            ['money', 1, 1, '9007199254741000'],
            ['main', 2, 0, '9007199254740993'],
            ['vat', 1, 0, '0'],
            ['equity', 0, 1, '9007199254741000'],
            ['owner', 1, 0, '9007199254741000'],
        ]);
    });

    it('сумма группы не зависит от вкладки и поиска, счётчик — зависит', () => {
        expect(brief(rows('balance', 'owner'))).toEqual([['equity', 0, 1, '9007199254741000'], ['owner', 1, 0, '9007199254741000']]);
        expect(brief(rows('archive', '', []))).toEqual([['current', 0, 1, '9007199254741000'], ['money', 1, 1, '9007199254741000'], ['old', 2, 0, '7']]);
    });

    it('свёрнутая группа не показывает вложенное', () => {
        expect(rows('active', '', []).map((row) => [row.item.id, row.open])).toEqual([['current', false], ['equity', false]]);
    });

    it('показывает счета статьи без группы на верхнем уровне', () => {
        const flat = [article('solo', null, 'Касса', 'asset', 'article')];
        const list = [account('cash', 'solo', '5')];
        expect(treeRows(flat, list, list, new Set(), '', 'active').map((row) => [row.item.id, row.depth])).toEqual([['cash', 0]]);
    });
});

describe('selectAccounts', () => {
    const ids = (tab: 'active' | 'balance' | 'archive', query = ''): string[] => selectAccounts(articles, accounts, tab, query).map((item) => item.id);

    it('отбирает по вкладке', () => {
        expect([ids('active'), ids('balance'), ids('archive')]).toEqual([['main', 'vat', 'owner'], ['main', 'owner'], ['old']]);
        expect(tabCounts(accounts)).toEqual({ active: 3, balance: 2, archive: 1 });
    });

    it('ищет по названию, коду и статье без регистра и «ё»', () => {
        expect(ids('active', ' РАСЧЕТНЫЕ ')).toEqual(['main']);
        expect(ids('active', 'acc_v')).toEqual(['vat']);
        expect(ids('active', 'Owner')).toEqual(['owner']);
        // Группа — не статья счёта.
        expect(ids('active', 'оборотные')).toEqual([]);
    });
});

describe('totals', () => {
    it('складывает стороны вместе с архивом и находит расхождение без потери точности', () => {
        expect(totals(articles, accounts)).toEqual({ asset: 9007199254741000n, passive: 9007199254741000n, difference: 0n });
        expect(totals(articles, [...accounts, account('more', 'capital', '-5')]).difference).toBe(5n);
    });
});

describe('раскрытие', () => {
    it('группы со счетами текущего отбора', () => {
        expect(groupIds(articles, selectAccounts(articles, accounts, 'active', ''))).toEqual(['current', 'money', 'equity']);
    });

    it('после сохранения раскрывает путь до счёта', () => {
        expect(revealed(articles, ['equity'], 'bank')).toEqual(['equity', 'money', 'current']);
    });
});

describe('адрес', () => {
    it('читает и пишет вкладку, поиск и окно, лишнее игнорирует', () => {
        expect(readUrl('?page=3&limit=10')).toEqual({ tab: 'active', query: '', create: false, edit: null });
        expect(readUrl('?tab=archive&q=ozon&edit=id-1')).toEqual({ tab: 'archive', query: 'ozon', create: false, edit: 'id-1' });
        expect(readUrl('?tab=wrong&create=1')).toEqual({ tab: 'active', query: '', create: true, edit: null });
        expect(toSearch({ tab: 'active', query: '', create: false, edit: null })).toBe('');
        expect(toSearch({ tab: 'balance', query: 'a b', create: true, edit: null })).toBe('?tab=balance&q=a+b&create=1');
    });
});
