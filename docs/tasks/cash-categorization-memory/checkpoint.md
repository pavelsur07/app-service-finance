## Current checkpoint

**Phase:** handoff
**Status:** ready for owner decision
**Stage base commit:** 9c3ad4a7b (база задачи)

### Completed
- Phase 0: замер «до» на проде (`measurements/before.md`), план.
- Stage 1: примеры из решений компании.
- Stage 2: контракт v1.5.0, промпт v5 файлом, `evals-compare --history --prompt`.
- Stage 3: сайт шлёт историю контрагента, промпт v5 текущий (отдельный PR поверх первого).

### Review status
- internal: финальное в свежей сессии — BLOCKER 0, IMPORTANT 3 закрыты, open: none
- external: Codex, 1 раунд — BLOCKER 0, IMPORTANT 4 (3 исправлены, 1 отклонена с причиной), open: none

### Exact next action
- #3208 влит и на проде (10.12.2026). Владелец: замер `evals-compare` на проде (три прогона, команды
  в `handoff.md`) → #3209, если v5 с историей не хуже v4, а v5 без истории не просел.

### Локальное окружение
- Тесты PHP: контейнер `asfccm-php` (БД `app_test_ccm` на `asfr-pg`, vendor из
  `.worktrees/cash-category-review`). ai-service: образ `ai-service-dev:ccm`.
