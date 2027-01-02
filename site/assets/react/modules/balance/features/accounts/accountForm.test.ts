import { indexItems } from '@/react/shared/reference-picker/model';
import { describe, expect, it } from 'vitest';
import { articleGroups, formOf, isDirty, validate } from './accountForm';
import type { AccountRow, ArticleRow } from './accounts.types';

const account: AccountRow = { id: 'a', articleId: 'bank', name: 'Основной', code: 'MAIN', allowNegative: false, archived: false, balance: '0', hasPostings: false, deletable: true };
const article = (id: string, type: 'asset' | 'passive', rest: Partial<ArticleRow> = {}): ArticleRow => ({ id, parentId: null, name: id, path: `Группа / ${id}`, type, kind: 'article', archived: false, ...rest });

describe('форма счёта', () => {
    it('требует название, статью и код', () => {
        expect(validate({ name: ' ', articleId: '', code: ' ', allowNegative: false }, null, [])).toEqual({ name: 'Укажите название.', articleId: 'Выберите статью.', code: 'Укажите код.' });
    });

    it('называет счёт, которым занят код, но не сам счёт', () => {
        const form = { ...formOf(account), code: ' MAIN ' };
        expect(validate(form, null, [account])).toEqual({ code: 'Код уже занят счётом «Основной».' });
        expect(validate(form, account, [account])).toEqual({});
    });

    it('замечает правки', () => {
        expect(isDirty(formOf(account), account)).toBe(false);
        expect(isDirty({ ...formOf(account), allowNegative: true }, account)).toBe(true);
        expect(isDirty(formOf(null), null)).toBe(false);
    });

    it('предлагает только действующие конечные статьи по сторонам', () => {
        const list = [article('root', 'asset', { kind: 'group' }), article('money', 'asset', { kind: 'group', parentId: 'root' }), article('bank', 'asset', { parentId: 'money' }), article('tax', 'asset', { parentId: 'root' }), article('old', 'asset', { archived: true }), article('group', 'asset', { kind: 'group' }), article('capital', 'passive')];
        const data = indexItems(articleGroups(list));
        expect(data.all.filter(i => i.selectable).map(i => i.id)).toEqual(['bank', 'tax', 'capital']);
        expect(data.map.get('bank')?.path).toBe('Актив › root › money');
        expect(data.map.get('capital')?.path).toBe('Пассив');
    });

    it('одинаковые подписи из разных групп различает полным путём', () => {
        const group = (id: string): ArticleRow => article(id, 'asset', { kind: 'group', path: id });
        const list = [group('current'), group('fixed'), article('a', 'asset', { parentId: 'current', name: 'Прочие', path: 'Оборотные / Прочие' }), article('b', 'asset', { parentId: 'fixed', name: 'Прочие', path: 'Внеоборотные / Прочие' })];
        const data = indexItems(articleGroups(list));
        expect(data.map.get('a')?.path).not.toBe(data.map.get('b')?.path);
    });
});
