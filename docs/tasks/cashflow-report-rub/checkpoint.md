## Current checkpoint

**Phase:** Handoff
**Status:** reviewing
**Stage base commit:** база задачи `4929862df46baf9eadde01b46643f6b5a88a1300`

### Completed
- Phase 0: бриф и решения Владельца — `TASK.md`; план из трёх Stage — `plan.md`.
- Stage 1 (курсы ЦБ в базе и их загрузка) — DONE, `stages/stage-1.md`, коммит `fc3c10933`.
- Stage 2 (расчёт отчёта в рублях) — DONE, `stages/stage-2.md`, коммит `d386ae2cd`.
- Stage 3 (страница отчёта) — DONE, `stages/stage-3.md`.

### Checks and baseline
- Baseline — первая строка `plan.md`.
- Stage 3: `tests/Functional/Finance` — OK (205 tests); twigcs и lint:twig — чисто.

### Review status
- internal: Stage 1–3 — open: none; итоговое ревью в свежей сессии — впереди
- external: Stage 1 и Stage 2 — по раунду, fixed without re-run; раунд на handoff — впереди

### Exact next action
- Полные гейты по одному (`unit`, `cs`, `strict`, `stan`, полный набор тестов), итоговое внутреннее
  ревью субагентом, внешнее ревью `site/bin/external-review.sh 4929862df --effort medium`,
  `handoff.md`, push ветки и PR, запрос Владельцу по `docs/workflow/release.md` (миграция + cron).

### Files to inspect first on resume
- `docs/tasks/cashflow-report-rub/stages/stage-3.md`
- `docs/workflow/release.md` — шаблон запроса для PR с миграцией
