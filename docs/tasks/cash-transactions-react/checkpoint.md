## Current checkpoint

**Phase:** Stage 4
**Status:** implementing
**Worktree:** `/home/deploy/projects/asf-cash-react`, ветка `feat/cash-transactions-react` от `origin/master` 17acbe1cd

### Completed
- Stage 1 — API чтения списка (`stages/stage-1.md`).
- Stage 2 — JSON-действия и CSRF (`stages/stage-2.md`).
- Stage 3 — React-остров и общие компоненты (`stages/stage-3.md`).

### Checks and baseline
- baseline: 166 тестов страницы операций — OK.
- окружение: свои `asfc-pg`/`asfc-redis` в сети `app-service-finance_default`; PHP — `docker run` образа `app-service-finance-site-php-cli`.

### Review status
- internal: Stage 1–3 — open: none
- external: pending (handoff)

### Exact next action
- Stage 4: план `stages/stage-4.md`, подключение острова, удаление Twig/JS, e2e, стенд.
