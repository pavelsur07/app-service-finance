## Current checkpoint

**Phase:** Stage 1 / Work item 1.1
**Status:** implementing
**Stage base commit:** 9c3ad4a7b

### Completed
- Phase 0: замер «до» на проде (`measurements/before.md`), план.

### Checks and baseline
- `phpunit tests/Integration/Cash/Application/CashAiCategorizationTest.php` — OK, 25 тестов.
- `pytest -m "not evals" tests/unit` (ai-service) — 194 passed, 1 skipped.

### Review status
- internal: не начато
- external: не начато

### Exact next action
- 1.1 — тесты отбора и порядка примеров в `CashAiCategorizationTest`.

### Files to inspect first on resume
- `site/src/Cash/Infrastructure/Query/CashCategorizationQuery.php` (`findExamplesFor`)
- `site/tests/Integration/Cash/Application/CashAiCategorizationTest.php`

### Локальное окружение
- Тесты PHP: контейнер `asfccm-php` (БД `app_test_ccm` на `asfr-pg`, vendor из
  `.worktrees/cash-category-review`). ai-service: образ `ai-service-dev:ccm`.
