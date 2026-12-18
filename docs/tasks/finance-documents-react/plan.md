# React-журнал документов ОПиУ

Цель — перенести три вкладки журнала `/documents/` на React по паттерну «Операции ДДС». Формы создания, копирования, просмотра и редактирования остаются существующими маршрутами. Один PR, без миграций и новых зависимостей.

Baseline до правок: `docker compose run --rm -T --no-deps site-php-cli php bin/phpunit -c phpunit.xml --filter "Document(IndexView|IndexFilter|ListResume|OperationIndexView|ForeignCurrencyView|RefundView|IndexListQuery)Test"` — 59 тестов, 322 assertions, OK.

## Stage 1. Backend (HIGH-LOCAL)

Stage base commit: `84848c742`.

- [x] 1.1 Зафиксировать baseline тестов Finance и добавить функциональные тесты JSON API (изолированность компании, фильтры, итоги, пагинация, возврат, валюта, восстановление состояния).
- [x] 1.2 Выделить получение данных страниц из существующих контроллеров, использовать DocumentListDTO, репозитории и сервисы валютной оценки без изменения правил. API GET `/api/finance/documents`, `/api/finance/documents/operations`, `/api/finance/documents/deleted`. DTO строк, справочников и итогов; OpenAPI.
- [x] 1.3 API DELETE `/api/finance/documents/{id}` и POST `/api/finance/documents/{id}/restore` с FINANCE_WRITE, CSRF, существующими Action и JSON-ошибками. Обновлять DocumentListState при успешных GET активных вкладок.
- [x] 1.4 Проверки, ревью, отчёт, коммит и draft PR.

DoD — JSON контракт покрывает данные всех трёх списков и сохраняет поведение и расчёты; HTML пока работает. Ревью: company scope, роли, CSRF, N+1, рублёвый итог, отсутствие курса, возвраты, пагинация.

## Stage 2. Frontend (HIGH-LOCAL)

Stage base commit: `8350f1ce4`.

- [x] 2.1 Тесты URL-фильтров, переходов, состояния страницы. React Widget/View/FilterBar/таблицы/диалоги, shared-компоненты и apiFetch. Суммы — серверные десятичные строки, форматирование Amount. Загрузка, ошибка, пустые состояния, отмена запросов. Перенос значений фильтров между вкладками, Back/Forward, восстановление после карточки.
- [x] 2.2 Три Twig shell, Vite entry, CSRF, ссылки на существующие маршруты; удалить неиспользуемую реализацию списков, адаптировать тесты HTML на shell/API/браузер. DS листы и OperationsPnl; адаптивные строки, меню и модалки.
- [x] 2.3 Проверить lint/build/test:unit/api:types:check, Twig и функциональные тесты; smoke на браузере, ревью, отчёт, коммит.

DoD — все вкладки доступны по старым URL, фильтры и пагинация обновляют список без перезагрузки, действия работают, функциональное равенство с прежним журналом, адаптивность. Ревью: URL, гонки, ошибка, доступность, формат сумм и отсутствие курса.

## Handoff
- [ ] Полные backend гейты, финальное внутреннее ревью в свежей сессии, внешний read-only review, фиксы, документация контрактов, handoff, Ready PR. Мерж и деплой — отдельное решение владельца.
