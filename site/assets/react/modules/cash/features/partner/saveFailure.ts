import { ApiError } from '@/api/client';

export interface SaveFailure {
    text: string;
    /** Доступ к компании закрыт: форму и операции больше не показываем. */
    closed: boolean;
    /** Операция уже записана, но с прежними данными: форму пора открыть заново, запись показать в списке. */
    recorded: boolean;
}

export const ACCESS_CLOSED = 'Доступ закрыт или выбор устарел. Выберите компанию заново.';

/**
 * Что показать после неудачного сохранения. Сбой сети, 5xx и нечитаемый ответ не говорят, записана ли
 * операция. Повтор с тем же ключом безопасен, а если она записана и данные изменились, сервер ответит 409.
 */
export function saveFailure(error: unknown): SaveFailure {
    const status = error instanceof ApiError ? error.status : 0;
    if (status === 403 || status === 404) {
        return { text: ACCESS_CLOSED, closed: true, recorded: false };
    }
    if (error instanceof ApiError && status >= 400 && status < 500) {
        return { text: error.message, closed: false, recorded: status === 409 };
    }

    return { text: 'Не удалось подтвердить сохранение. Повторите, не меняя данные: второй раз операция не запишется.', closed: false, recorded: false };
}
