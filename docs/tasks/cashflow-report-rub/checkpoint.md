## Current checkpoint

**Phase:** handoff
**Status:** waiting for the owner decision
**Stage base commit:** база задачи `4929862df46baf9eadde01b46643f6b5a88a1300`

### Completed
- Stage 1–3 — DONE (`stages/stage-1.md` … `stage-3.md`).
- Handoff: гейты, итоговое внутреннее ревью (MINOR 4 исправлены), внешнее ревью (IMPORTANT 1 исправлена),
  слияние с master, PR #3231 — `handoff.md`.

### Exact next action
- После ответа Владельца «run the migration and deploy #3231»: merge → push-прогон ожидаемо останавливается
  на проверке версий схемы → `gh workflow run deploy.yml --ref master -f production_action=release
  -f release_sha=<полный SHA merge-коммита>` → приёмка через read-only wrappers: таблица `fx_rate`
  заполнена после первого запуска cron, тождества отчёта компании с валютой.

### Files to inspect first on resume
- `docs/tasks/cashflow-report-rub/handoff.md`
- `docs/workflow/release.md`
