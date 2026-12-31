import { describe, expect, it } from 'vitest';
import type { CategoryCard } from './cashflowCategories.types';
import { cardState, isDirty, newState, saveFailure, toRequest, validate } from './categoryForm';

const options = { parents: [], plCategories: [], parentId: 'p' };
const card = (over: Partial<CategoryCard> = {}): CategoryCard => ({
    id: 'a', name: 'Аренда', code: 'RENT', description: null, status: 'active', flowKind: 'OPERATING', sort: 10, parentId: null, parentName: null,
    allowPlDocument: false, plCategoryId: null, system: false, parentLocked: false, blockedReason: null, transactions: 0, form: options, ...over,
});

describe('форма статьи ДДС', () => {
    it('новая: родитель подставлен, вид деятельности наследуется', () => {
        const state = { ...newState(options), name: ' Аренда ' };
        expect(toRequest(state, null, 'key')).toMatchObject({ id: 'key', name: 'Аренда', code: null, parentId: 'p', flowKind: null, sort: 0 });
        expect(toRequest({ ...state, parent: '', flowKind: 'INVESTING' }, null, 'key')).toMatchObject({ parentId: null, flowKind: 'INVESTING' });
    });

    it('закрытые поля уходят как null', () => {
        const system = card({ system: true, parentLocked: true, flowKind: 'TECHNICAL', parentId: 'p' });
        expect(toRequest(cardState(system), system, 'key')).toMatchObject({ id: null, name: null, code: null, sort: null, parentId: null, flowKind: null });
        const coded = card({ parentLocked: true, parentId: 'p' });
        expect(toRequest(cardState(coded), coded, 'key')).toMatchObject({ name: 'Аренда', sort: 10, parentId: null, flowKind: null });
    });

    it('проверка и признак изменений', () => {
        const state = cardState(card());
        expect(validate({ ...state, name: ' ', sort: '1.5' }, false)).toEqual({ name: 'Введите наименование.', sort: 'Введите целое число.' });
        expect(validate({ ...state, name: '' }, true)).toEqual({});
        expect([isDirty(state, cardState(card())), isDirty({ ...state, sort: '11' }, state)]).toEqual([false, true]);
    });

    it('непредвиденная ошибка — общий текст', () => {
        expect(saveFailure(new Error('x'))).toEqual({ message: 'Не удалось сохранить статью. Попробуйте ещё раз.', fields: {} });
    });
});
