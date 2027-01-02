import createClient from 'openapi-fetch';
import type { paths } from './schema';

/**
 * Типизированный клиент для внутреннего API VashFinDir.
 *
 * # Аутентификация
 * Через session cookie PHPSESSID, credentials: 'include' отправляется
 * автоматически для всех запросов.
 *
 * # CSRF
 * Защита обеспечивается на уровне cookie policy (SameSite=Lax на
 * PHPSESSID, см. config/packages/framework.yaml). Это стандартная
 * практика для cookie-based API в одном origin с UI.
 *
 * Если в будущем будут выделяться кросс-доменные клиенты или
 * публичный API — потребуется явный CSRF-токен через заголовок
 * X-CSRF-Token и соответствующий ExceptionSubscriber на бэке.
 * Это отдельная задача уровня реформы API.
 *
 * # Ошибки
 * Формат нового кода — `{error: {code, message, fields?}}` (схема Error),
 * `apiFetch` превращает его в `ApiError`. Часть старых эндпоинтов отдаёт
 * legacy-форматы. RFC 7807 (схема Problem) — только внешний Bearer-API
 * `/api/external/v1`, этот клиент его не вызывает.
 */
export const api = createClient<paths>({
    baseUrl: '',
    credentials: 'include',
    // fetch берётся при вызове, а не при загрузке модуля: assets/page_company.js добавляет к нему компанию страницы.
    // eslint-disable-next-line no-restricted-syntax -- сам клиент API
    fetch: (request) => globalThis.fetch(request),
});

// Публичные импорты и поведение старых островов сохранены.
import { createApiFetch } from '../../packages/api/src';
export { ApiError, type ApiFetchOptions } from '../../packages/api/src';

export const apiFetch = createApiFetch({
    onUnauthenticated: () => window.location.assign('/login'),
});
