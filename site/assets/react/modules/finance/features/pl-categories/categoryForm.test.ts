import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import { suggestions, undoSuggestions, withSuggestions } from './assistant';
import { cardState, isDirty, newState, saveFailure, toRequest, validate, valueLabel } from './categoryForm';
import type { CategoryCard, FormOptions } from './plCategories.types';

const options: FormOptions = { parents: [{ id: 'p', name: 'Расходы', level: 1 }], variables: [], parentId: 'p' };
const card = (over: Partial<CategoryCard> = {}): CategoryCard => ({
    id: 'a', name: 'Аренда', code: 'RENT', parentId: null, sortOrder: 10, type: 'LEAF_INPUT', flow: 'EXPENSE', expenseType: 'opex', format: 'MONEY',
    weightInParent: '-1.0000', formula: null, calcOrder: null, blockedReason: null, exitLinks: [], usedInFormulas: [], form: options, ...over,
});

describe('форма статьи ОПиУ', () => {
    it('новая: родитель из адреса, место назначает сервер', () => {
        const state = { ...newState(options), name: ' Аренда ', formula: '  ' };
        expect(toRequest(state, 'key')).toEqual({
            id: 'key', name: 'Аренда', code: null, parent: 'p', sortOrder: null, type: 'LEAF_INPUT', flow: 'NONE', expenseType: 'other', format: 'MONEY',
            weightInParent: '1', formula: null, calcOrder: null,
        });
    });

    it('правка: вес без хвостовых нулей, числа и корень', () => {
        expect(['-1.0000', '10.0000', '0.5000', '100', '1.0500'].map((weightInParent) => cardState(card({ weightInParent })).weightInParent)).toEqual(['-1', '10', '0.5', '100', '1.05']);
        expect(toRequest({ ...cardState(card()), calcOrder: '5' }, null)).toMatchObject({ id: null, parent: null, sortOrder: 10, calcOrder: 5, weightInParent: '-1' });
    });

    it('проверка и признак изменений', () => {
        const state = cardState(card());
        expect(validate(state)).toEqual({});
        expect(Object.keys(validate({ ...state, name: ' ', sortOrder: '1.5', weightInParent: '1e3', calcOrder: '2147483648' }))).toEqual(['name', 'sortOrder', 'weightInParent', 'calcOrder']);
        expect([isDirty(state, cardState(card())), isDirty({ ...state, flow: 'NONE' }, state)]).toEqual([false, true]);
    });

    it('отказ: известные поля — у полей, прочее — в сводку', () => {
        expect(saveFailure(new ApiError(422, 'validation_failed', 'Проверьте', { code: 'Занят', id: 'Ключ' }))).toEqual({ message: 'Ключ', fields: { code: 'Занят' } });
        expect(saveFailure(new ApiError(422, 'validation_failed', 'Проверьте', { code: 'Занят' })).message).toBeNull();
        expect(saveFailure(new Error('x')).message).toBe('Не удалось сохранить статью. Попробуйте ещё раз.');
    });

    it('подсказка: только отличия и допустимые значения', () => {
        const state = cardState(card());
        const found = suggestions({ name: 'Аренда', parent: 'p', type: 'OTHER', flow: 'INCOME', formula: 5, unknown: 'x' }, state, options);
        expect(found.map(({ field, value }) => [field, value])).toEqual([['parent', 'p'], ['flow', 'INCOME']]);
        expect(suggestions({ parent: 'чужой' }, state, options)).toEqual([]);
        expect([valueLabel('parent', 'p', options), valueLabel('parent', '', options), valueLabel('flow', 'INCOME', options), valueLabel('code', '', options)]).toEqual(['Расходы', 'корневая статья', 'Доход', 'пусто']);

        // Отмена возвращает только то, что после подстановки не правили.
        const filled = { ...withSuggestions(state, found), flow: 'NONE' as const };
        expect(undoSuggestions(filled, state, found)).toEqual({ ...state, flow: 'NONE' });
    });
});
