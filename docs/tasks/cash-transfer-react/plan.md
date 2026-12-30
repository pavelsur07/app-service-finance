# cash-transfer-react: переводы между счетами на React

Страницы перевода переходят с Twig на React по образцу `cash-operation-card-react`: Twig отдаёт оболочку, остров
работает через `/api/cash/transfers`.

| Страница | Адрес | Сейчас |
|---|---|---|
| Создание | `/finance/cash-transfers/new` | `new.html.twig`, `_form`, `cash_transfer.js` |
| Правка | `/finance/cash-transfers/{id}/edit` | `edit.html.twig`, `_form` |
| Просмотр | `/finance/cash-transfers/{id}` | `show.html.twig` |
| Удалённые | `/finance/cash-transfers/deleted` | `deleted_index.html.twig` |

Класс: Large. Миграций и новых зависимостей нет. Один PR.

## Правила переноса

- Адреса и имена GET-маршрутов прежние. HTML POST создания, правки, удаления и восстановления уходят.
- Запись — прежние `CreateCashTransferAction`, `UpdateCashTransferAction`, `CashTransferLifecycleAction`: блокировки, курс,
  закрытый период, пересчёт остатков не меняются. Поля проверяет та же форма `CashTransferType`.
- Суммы — строки. Курс считает сервер.

## Осознанные отличия от Twig

- Без права записи кнопок изменения нет, форма только для чтения; раньше запрос получал 403.
- Для счетов в одной валюте сумма поступления повторяет сумму списания и не вводится: разные суммы сервер и так отклоняет.
- Повтор создания с тем же ключом и другими данными — 409, а не успех со старыми данными.
- Правка перевода с архивным или крипто-счётом: причина написана на странице перевода, кнопки «Редактировать» нет.
- Восстановление из списка удалённых оставляет в списке.

## Stage 1: API и оболочки
Risk: HIGH-LOCAL (эндпоинты записи денег)
Definition of Done: `GET /form`, `GET /deleted`, `GET/PUT/DELETE /{id}`, `POST`, `POST /{id}/restore`; права, CSRF, изоляция
компаний, повтор, устаревшая версия, закрытый период, архивный счёт — в тестах; OpenAPI и `schema.d.ts`.
Work items: 1.1 тесты; 1.2 чтение; 1.3 запись; 1.4 оболочки.
Stage checks: phpunit Cash, PHPStan и CS изменённых файлов, `api:types:check`.
Reviewer focus: IDOR, идемпотентность, версия.

## Stage 2: страницы на React и чистка
Risk: MEDIUM
Definition of Done: четыре страницы; удалены Twig-шаблоны, `cash_transfer.js`, POST-контроллеры; `ARCHITECTURE.md`, changelog.
Work items: 2.1 состояние формы и vitest; 2.2 экраны; 2.3 удаление; 2.4 e2e и документы.
Stage checks: lint, typecheck, vitest, build, phpunit Cash, браузер на 1440, 1280 и 390 px.
Reviewer focus: потерянные состояния и тексты.

## Handoff
Полные гейты, внутреннее ревью в свежей сессии, внешнее — один раунд.
