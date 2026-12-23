import { describe, expect, it } from 'vitest';
import type { UnitExtendedResponse } from './unitExtended.types';
import { INITIAL_LOAD_STATE, unitExtendedLoadReducer } from './unitExtendedLoad';

const response = { items: [], totals: { revenue: 1000 }, unallocated: null } as unknown as UnitExtendedResponse;
const loaded = unitExtendedLoadReducer(INITIAL_LOAD_STATE, { type: 'loaded', data: response });

describe('unitExtendedLoadReducer', () => {
    it('успешный ответ кладёт данные и снимает загрузку', () => {
        expect(loaded).toEqual({ data: response, isLoading: false, error: null });
    });

    it('новый запрос снимает прежнюю ошибку', () => {
        const failed = unitExtendedLoadReducer(INITIAL_LOAD_STATE, { type: 'failed', error: 'Сбой' });

        expect(unitExtendedLoadReducer(failed, { type: 'started' })).toEqual({ data: null, isLoading: true, error: null });
    });

    it('ошибка после смены отбора убирает суммы прежнего отбора', () => {
        const loading = unitExtendedLoadReducer(loaded, { type: 'started' });

        expect(unitExtendedLoadReducer(loading, { type: 'failed', error: 'Сбой' })).toEqual({ data: null, isLoading: false, error: 'Сбой' });
    });
});
