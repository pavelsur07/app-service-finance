## Current checkpoint

**Phase:** Stage 3 / Work item 3.1
**Status:** implementing
**Stage base commit:** <коммит Stage 2>

### Completed
- Phase 0: замер «до» на проде (`measurements/before.md`), план.
- Stage 1 (`abf0afa8e`): примеры из решений компании.
- Stage 2: контракт v1.5.0, промпт v5 файлом, `evals-compare --history --prompt`.

### Checks and baseline
- `phpunit tests/Integration/Cash/Application/CashAiCategorizationTest.php` — OK, 25 тестов.
- `pytest -m "not evals" tests/unit` (ai-service) — 194 passed, 1 skipped.

### Review status
- internal: Stage 1 и Stage 2 — итерация 1, open: none
- external: не начато

### Exact next action
- 3.1 — тесты `history` в запросе сайта (ветка `feat/cash-categorization-history` от этой).

### Files to inspect first on resume
- `site/src/Cash/Infrastructure/Query/CashCategorizationQuery.php` (`findExamplesFor`)
- `site/tests/Integration/Cash/Application/CashAiCategorizationTest.php`

### Локальное окружение
- Тесты PHP: контейнер `asfccm-php` (БД `app_test_ccm` на `asfr-pg`, vendor из
  `.worktrees/cash-category-review`). ai-service: образ `ai-service-dev:ccm`.
