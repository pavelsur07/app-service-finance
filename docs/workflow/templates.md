# Шаблоны рабочих документов

Когда какой документ нужен — `AGENTS.md` §4 (таблица классификации). Fast Path, XS и
Small документов не создают: отчёт — описание PR. Large-задача держит
всё в `docs/tasks/<id>/`: `plan.md`, `checkpoint.md`, `stages/stage-<N>.md`,
`handoff.md`.

## plan.md

```md
# <id>: <цель задачи>

Baseline: `<команда>` — <результат, pre-existing failures>

## Stage 1: <интегрированный результат>
Risk: LOW | MEDIUM | HIGH-LOCAL
stage_base_commit: <записать перед первым Work item>
Definition of Done:
- <наблюдаемое поведение>
- <обязательные тесты>
- <документация: ARCHITECTURE.md при новом Facade/Enum/Entity>
- <что явно исключено>
Work items:
- 1.1 — <шаг>
- 1.2 — <шаг>
Stage checks:
- <команды>
Reviewer focus:
- <на что смотреть ревьюеру>

## Stage 2: ...
```

Ориентир — 2–5 Stage. Идентификаторы `1.1`, `1.2.1` — Work items, не Stage.
Backend и frontend — в разных Stage.

Задача с новым или изменённым API добавляет в `plan.md` раздел до первого Stage:

```md
## Контракт API
| Метод и путь | Право | Запрос (DTO) | Ответ (DTO) | Ошибки (HTTP, code) |
|---|---|---|---|---|
Совместимость: <кто уже вызывает; ломающее изменение — да/нет>
Удаляется: <шаблоны, FormType, контроллеры старого экрана>
```

## checkpoint.md

```md
## Current checkpoint

**Phase:** Stage N / Work item N.M / handoff / stopped
**Status:** planned | implementing | checking | reviewing | fixing | stopped | done
**Stage base commit:** <commit>

### Completed
- ...

### Checks and baseline
- `<команда>` — <результат>

### Review status
- internal: iteration <n>, open: none
- external: round <n>, result: REVIEW_GREEN | fixed without re-run | pending

### Exact next action
- ...

### Files to inspect first on resume
- ...
```

Обновлять после каждого Work item, каждого Stage, перед каждым STOP и перед
концом незавершённой сессии. При возобновлении сначала сверить с `git status`.

## stages/stage-N.md — Stage Report

Только для верхнеуровневого Stage Large-задачи. Репозиторный checklist перед
заполнением — `docs/workflow/stage-report.md`.

```md
### Stage <N>: <title> — DONE

**Risk:** LOW | MEDIUM | HIGH-LOCAL
**Stage base commit:** `<commit>`
**Work items:** N.1, N.2, ...

#### What was done
- ...

#### Files changed
- `path` — new/modified

#### Definition of Done
- [x] ...

#### Checks
- baseline: `<команда>` — <результат>
- targeted / module / full: `<команда>` — <результат>

#### Internal review
- iterations: <n>; BLOCKER/IMPORTANT: none; MINOR fixed: ...; FOLLOW-UP: ...

#### External review
- required: yes (HIGH-LOCAL Stage, дифф > ~500 строк) | no (остальные Stage — только internal; раунд на handoff)
- rounds: <n>; result: REVIEW_GREEN | fixed without re-run
- confirmed fixed: ... ; rejected with reason: ... ; reviewer limitations: ...

#### Risks / reviewer focus
- ...

#### Next
- continue to Stage <N+1> automatically | handoff
```

### Фронтовый Stage — отличия

Чеклист перед заполнением — `docs/workflow/stage-report-frontend.md`. В блоке
Checks перечислять реально существующие команды. Для `site/`: `npm run lint`,
`npm run typecheck`, `npm run build`, `npm run test:unit`, при изменении контракта
`npm run api:types:check`; тестов компонентов нет, их прогон не заявлять. Для `apps/`: `make front-typecheck front-lint front-test
front-build`. Плюс записать, что именно проверено ручным smoke. Дополнительно указать новые Vite entry и точки
монтирования, изменения CSS кита или DS-слоя легаси и размер бандла до и
после.

## handoff.md

```md
# <id> — handoff

**Branch:** `<branch>` · **PR:** <url> · **CI:** <status>

## Summary of stages
- Stage 1 — ...
- Stage 2 — ...

## Files changed
- ...

## Migrations
- <файл> — reversible | irreversible, backup/rollback plan: ...

## Public API / contract changes
- none | ...

## Checks
- `<команда>` — <результат>

## Reviews
- internal: iterations <n>
- external: rounds <n>, result ..., rejected with reason ...

## Risks, limitations, follow-ups
- ...

## Owner decision
Ready: PR #<n> "<title>" — merge into master with automatic production deploy?
Reply: "merge and deploy #<n>"
```

PR с миграцией — форма запроса из `docs/workflow/release.md`.

## STOP-сообщение

Только для условий `AGENTS.md` §3.4.

```text
STOP — owner action required

Completed:
- ...

Reason for stopping:
- ...

Recommendation:
- ...

To continue, reply:
"<точный ожидаемый ответ>"
```

При нескольких вариантах — рекомендовать один и дать готовый ответ для каждого.
Ответ должен быть достаточным, чтобы не задавать тот же вопрос второй раз.
