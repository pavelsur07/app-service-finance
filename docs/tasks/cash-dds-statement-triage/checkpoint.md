## Current checkpoint

**Phase:** Stage 3 / Work item 3.1
**Status:** implementing
**Stage base commit:** коммит Stage 1 (см. git log)

### Completed
- Stage 1 — `stages/stage-1.md`
- Stage 2 — `stages/stage-2.md`, внешнее ревью этапов 1–2 пройдено

### Окружение
- Тесты: `docker compose run` с отдельным томом на `/app/var/cache` и `/app/var/log` (готовый кеш принадлежит другому uid).
- php-cs-fixer — только с `.php-cs-fixer.php`.

### Exact next action
- страница `/finance/cash-transactions/assign` и React-остров `cash-assignment`
