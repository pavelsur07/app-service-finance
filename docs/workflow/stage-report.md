# Self-review checklist верхнеуровневого Stage

Шаблон Stage Report — `docs/workflow/templates.md`; когда он нужен — `AGENTS.md` §4–5.
Ниже — проверки, специфичные для этого репозитория.

Запускать после интеграции всех Work items. Если хоть один пункт красный — Stage не закрыт.

**Соответствие правилам:**
- [ ] Изменения строго в рамках цели Stage (нет out-of-scope правок)
- [ ] Структура каталогов модуля — `docs/workflow/new-module.md`
- [ ] Naming, модификаторы классов (`final` / `final readonly` / `class`) — раздел «Правила PHP» соблюдён
- [ ] Существующие Facade и Enum взяты из `ARCHITECTURE.md`, не выдуманы
- [ ] Не задет ни один пункт раздела «Глобальные запреты»

**Безопасность:**
- [ ] Каждый Repository-метод принимает `string $companyId`
- [ ] В контроллерах есть `getActiveCompany()` перед обращением к данным
- [ ] Нет `$repo->find($id)` без companyId (IDOR-проверка)
- [ ] Нет логирования паролей / токенов / PII

**Качество кода:**
- [ ] CS и PHPStan по изменённым файлам и каталогу модуля — чисто (полные `make site-cs-check`, `make site-stan` — один раз на handoff, `AGENTS.md` §5)
- [ ] Нет `dump()` / `dd()` / `var_dump()`
- [ ] Нет N+1 (проверено через Profiler / `doctrine.debug` при ручном smoke-тесте)
- [ ] На списочных эндпоинтах — Pagerfanta с лимитом ≤ 200
- [ ] Новые FK-поля имеют индексы в миграции

**Тесты:**
- [ ] Минимум по таблице «Тесты — минимум» (`CLAUDE.md`) написан
- [ ] Тесты модуля зелёные либо документирована доказанно несвязанная pre-existing ошибка (полный `make site-test` — на handoff, `AGENTS.md` §6)
- [ ] Тесты не «приглажены» под код — проверяют поведение

**Документация:**
- [ ] Добавил Facade / Facade-метод / Enum / Entity → раздел модуля в `ARCHITECTURE.md` обновлён, строка в `docs/architecture/changelog.md` добавлена
- [ ] Изменения публичного API → OpenAPI / README модуля обновлены

**Stage Report:**
- [ ] Создан Stage Report по шаблону из `docs/workflow/templates.md`, сохранён в `docs/tasks/<id>/stages/stage-<N>.md`
- [ ] Внешнее ревью проведено там, где его требует `AGENTS.md` §7.2 (handoff; плюс конец HIGH-LOCAL Stage с диффом больше ~500 строк); результат — `REVIEW_GREEN` или «fixed without re-run» с доказательством
- [ ] Коммит сделан с Conventional Commits префиксом, сообщение отражает цель Stage

