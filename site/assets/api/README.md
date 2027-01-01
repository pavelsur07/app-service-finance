# API-контракт фронта

Этот каталог — **сгенерированный мост** между OpenAPI-спекой бэкенда (Symfony + Nelmio) и TypeScript-кодом фронта.

## Файлы

- `schema.d.ts` — **автогенерируется**. НЕ править руками. Содержит типы всех API-эндпоинтов и DTO-схем.
- `client.ts` — `apiFetch`, единая точка вызова API.

## Когда регенерировать типы

Запусти `make api-types` после любого изменения в бэке:

- Добавил/изменил эндпоинт под `/api`
- Изменил Request/Response-DTO
- Изменил `#[OA\Schema]` атрибут
- Обновил `config/packages/nelmio_api_doc.yaml`

После генерации — закоммить `schema.d.ts` в git вместе с кодом бэка. CI проверяет соответствие.

## Как использовать

Чтение экрана — `useResource` из `@/react/shared/lib/useResource`, остальное — `apiFetch`
(`CLAUDE.frontend.md`, «Данные»). Типы ответов — из `schema.d.ts`:

```typescript
import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type Snapshot = components['schemas']['SnapshotResponse'];

const snapshot = await apiFetch<Snapshot>(url, { signal });
```

Ответ не 2xx — `ApiError` с `status`, `code`, `message` и `fields` (ошибки полей формы).

## Как проверить, что типы работают

`npm run typecheck` в `site-frontend`: обращение к полю, которого нет в схеме, — ошибка.
`npm run build` типы не проверяет. Тип в `apiFetch<T>` указывает автор вызова: соответствие
типа адресу компилятор не сверяет.

## Безопасность

- **Auth:** session cookie `PHPSESSID` (form_login на `/login`)
- **CSRF:** `SameSite=Lax` на cookie (см. `config/packages/framework.yaml`) — защита от cross-site запросов на уровне браузера
- **API в том же origin**, что и UI — кросс-доменные вызовы не поддерживаются

Если разрабатывается интеграция с внешним доменом или мобильным клиентом — `client.ts` не подходит, нужен отдельный клиент с API-token или JWT auth. Это требует реформы firewall на бэке (отдельная задача, не в этой серии PR).
