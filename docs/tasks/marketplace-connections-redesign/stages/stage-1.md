### Stage 1: исключение в ADR, колонка `name`, модель статуса и кабинета — DONE

**Risk:** HIGH-LOCAL (миграция, легаси-модуль)
**Stage base commit:** `f3dc6a5ee`
**Work items:** 1.1–1.4

#### What was done
- ADR 2026-12-18: подключения — живая зона Marketplace (ARCHITECTURE.md: таблица модулей, ADR, раздел страницы), CLAUDE.md, changelog.
- Миграция `Version20261218180000`: `marketplace_connections.name VARCHAR(100) NULL`; down отказывается, если названия уже есть.
- `MarketplaceConnection::rename()` (trim, пустое → null, ≤ 100).
- Создание Seller и «Настройки» сохраняют название; > 100 → flash, без записи.
- `editConnection` грузит подключение через `findByIdAndCompany()` вместо `find()` + сравнения: минус 4 записи baseline, из них одна `controllerUnscopedFind`.
- `MarketplaceConnectionState`, `MarketplaceCabinetView`.

#### Checks
- unit: 17 новых — OK; functional: MarketplaceConnectionNameTest 5 — OK; 4 прежних файла подключений — OK (68); SchemaInSyncWithMigrationsTest — OK.
- PHPStan по изменённым файлам — OK (baseline −4); php-cs-fixer — 0 файлов.

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none; MINOR fixed: форма без поля `name` больше не стирает название.

#### External review
- required: no (диф < 500 строк; раунд на handoff)

#### Next
- Stage 2 автоматически
