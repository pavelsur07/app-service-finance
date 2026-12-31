import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import { initialState, isDirty, saveFailure, toRequest, validate } from './counterpartyForm';

const state = { ...initialState(null), name: 'ООО Ромашка' };

describe('форма контрагента', () => {
    it.each([
        [{ name: '  ' }, ['name']],
        [{ name: '\u200B\u00A0' }, ['name']],
        [{ inn: '\u202C7701000001\u200B' }, []],
        [{ inn: '123' }, ['inn']],
        [{ inn: '77010000012' }, ['inn']],
        [{ inn: '7701000001', kpp: '12' }, ['kpp']],
        [{ kpp: '770101001' }, ['kpp']],
        [{ inn: ' 7701000001 ', kpp: '770101001' }, []],
        [{ inn: '770100000112' }, []],
    ])('проверка %j', (patch, fields) => {
        expect(Object.keys(validate({ ...state, ...patch }))).toEqual(fields);
    });

    it('пустые реквизиты уходят как null, пробелы по краям срезаются', () => {
        expect(toRequest({ ...state, name: '\u200B ООО\u00A0', inn: ' ', kpp: '' }, 'key')).toEqual({ id: 'key', name: 'ООО', inn: null, kpp: null, type: 'LEGAL_ENTITY' });
    });

    it('несохранённое — только отличие от начального', () => {
        expect([isDirty(state, { ...state }), isDirty(state, { ...state, type: 'NATURAL_PERSON' })]).toEqual([false, true]);
    });

    it('занятый ИНН — у поля', () => {
        expect(saveFailure(new ApiError(422, 'validation_failed', 'Проверьте поля формы.', { inn: 'Занят.' }))).toEqual({ message: null, fields: { inn: 'Занят.' } });
    });
});
