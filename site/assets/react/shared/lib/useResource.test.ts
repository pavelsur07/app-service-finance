import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import { currentData, INITIAL_RESOURCE, resourceReducer, toResourceError } from './useResource';

const loaded = resourceReducer<number>(INITIAL_RESOURCE, { type: 'loaded', data: 1, url: '/a' });
const failure = { text: 'Сбой', invalid: false, denied: false, notFound: false };

describe('resourceReducer', () => {
    it('первая загрузка — без данных', () => {
        expect(INITIAL_RESOURCE).toEqual({ data: null, dataUrl: null, loading: true, error: null });
    });

    it('перечитывание оставляет прежние данные', () => {
        expect(resourceReducer(loaded, { type: 'started' })).toEqual({ data: 1, dataUrl: '/a', loading: true, error: null });
    });

    it('ошибка убирает данные прежнего адреса', () => {
        const loading = resourceReducer(loaded, { type: 'started' });

        expect(resourceReducer(loading, { type: 'failed', error: failure })).toEqual({ data: null, dataUrl: null, loading: false, error: failure });
    });

    it('ошибка остаётся до ответа на повтор, успех её снимает', () => {
        const failed = resourceReducer(loaded, { type: 'failed', error: failure });
        const retrying = resourceReducer(failed, { type: 'started' });

        expect(retrying).toEqual({ data: null, dataUrl: null, loading: true, error: failure });
        expect(resourceReducer(retrying, { type: 'loaded', data: 2, url: '/b' })).toEqual({ data: 2, dataUrl: '/b', loading: false, error: null });
    });
});

describe('toResourceError', () => {
    it.each([
        [400, true, false, false],
        [422, true, false, false],
        [403, false, true, false],
        [404, false, false, true],
        [500, false, false, false],
    ])('HTTP %i', (status, invalid, denied, notFound) => {
        expect(toResourceError(new ApiError(status, 'x', 'Текст сервера'))).toEqual({ text: 'Текст сервера', invalid, denied, notFound });
    });

    it('не ответ API — общий текст', () => {
        expect(toResourceError(new Error('boom'))).toEqual({ text: 'Не удалось загрузить данные.', invalid: false, denied: false, notFound: false });
    });
});

describe('ответ для автоматической навигации', () => {
    it('при возврате на другую страницу прежний ответ доступен только для показа', () => {
        expect(currentData(loaded, '/b')).toBeNull();
        expect(currentData(loaded, '/a')).toBe(1);
        expect(currentData(resourceReducer(loaded, { type: 'started' }), '/a')).toBeNull();
    });
});
