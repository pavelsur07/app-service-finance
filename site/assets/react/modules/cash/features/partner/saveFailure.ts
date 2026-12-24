import { ApiError } from '@/api/client';

export interface SaveFailure {
    text: string;
    /** Доступ к компании закрыт: форму и операции больше не показываем. */
    closed: boolean;
}

export const ACCESS_CLOSED = 'Доступ закрыт или выбор устарел. Выберите компанию заново.';

/**
 * Что показать после неудачного сохранения. Сбой сети, 5xx и нечитаемый ответ не говорят, записана ли
 * операция; повтор с тем же ключом безопасен, но изменённые данные после записи сервер не примет.
 */
export function saveFailure(error: unknown): SaveFailure {
    const status = error instanceof ApiError ? error.status : 0;
    if (status === 403 || status === 404 || status === 409) {
        return { text: ACCESS_CLOSED, closed: true };
    }
    if (error instanceof ApiError && status >= 400 && status < 500) {
        return { text: error.message, closed: false };
    }

    return { text: 'Не удалось подтвердить сохранение. Повторите, не меняя данные: второй раз операция не запишется.', closed: false };
}
