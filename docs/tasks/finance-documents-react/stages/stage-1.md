# Stage 1. API журнала ОПиУ

**Risk:** HIGH-LOCAL · **Base:** `84848c742`

- Добавлены чтение трёх списков, удаление и восстановление через существующие Action; DTO и сгенерированный OpenAPI.
- Фильтры и рублёвая оценка используют прежние DTO, репозитории и сервисы. Исправлена загрузка и tenant scope справочников удалённых документов. API помнит нормализованный адрес активной вкладки.
- Read-only участник имеет доступ к спискам, мутации требуют FINANCE_WRITE и CSRF. Чужой документ — 404.

## Проверки

- Baseline старого журнала — 59 тестов, 322 assertions.
- Красный тест API — 404 (маршрут отсутствовал). `php bin/phpunit -c phpunit.xml --filter 'DocumentJournalApiTest|ModuleWriteGateCoverageTest'` в контейнере `finance-documents-dev` — 6 тестов, 56 assertions после замечаний ревью.
- Focused PHPStan и PHP CS Fixer — OK по результатам backend-реализации. Полные проверки на handoff.
- Генерация типов OpenAPI и `api:types:check` — OK, включая обязательный CSRF header после ревью.

## Ревью

- Внутреннее: BLOCKER 0, IMPORTANT 1 (изоляция и загрузка связей удалённых документов) — исправлено, повторные проверки зелёные. Открытых BLOCKER/IMPORTANT нет.
- Внешнее: Claude Code, один раунд `REVIEW_GREEN` (1496 строк). BLOCKER 0, IMPORTANT 0, MINOR 3. Все три исправлены локально (нормализованные фильтры удалённых, обязательный CSRF header в OpenAPI, список маршрутов subscriber), API тесты повторены зелёными.
- Старые HTML-контроллеры в этом коммите работают по прежней схеме; следующий Stage заменяет их оболочкой React.
