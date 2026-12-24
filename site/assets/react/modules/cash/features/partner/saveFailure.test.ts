import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import { saveFailure } from './saveFailure';

describe('saveFailure', () => {
    it.each([403, 404, 409])('HTTP %i — доступ к компании закрыт', (status) => {
        expect(saveFailure(new ApiError(status, 'x', 'Текст сервера')).closed).toBe(true);
    });

    it.each([0, 200, 500, 502])('статус %i — неизвестно, записалось ли: форма остаётся, повтор безопасен', (status) => {
        expect(saveFailure(new ApiError(status, 'x', 'Текст сервера'))).toEqual({
            closed: false, text: 'Не удалось подтвердить сохранение. Повторите, не меняя данные: второй раз операция не запишется.',
        });
    });

    it('422 — текст сервера', () => {
        expect(saveFailure(new ApiError(422, 'x', 'Проверьте реквизиты операции.'))).toEqual({ closed: false, text: 'Проверьте реквизиты операции.' });
    });
});
