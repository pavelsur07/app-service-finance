### Stage 2: сервис принимает историю и умеет замер — DONE

**Risk:** MEDIUM (публичный контракт, аддитивно)
**Stage base commit:** `abf0afa8e`
**Work items:** 2.1, 2.2, 2.3, 2.4

#### What was done
- Контракт `ai-task` v1.5.0: необязательное `categorize_payload.operations[].history` — до 3 записей
  `category_id`, `count`, `last_date`; статья вне справочника — ошибка входа: задача завершается `failed` с `invalid_payload`.
- Промпт `categorize_transactions/v5` лежит файлом; текущим остаётся v4 (`PROMPT_VERSION` не менялся).
- `evals-compare --history` — история контрагента из остальных кейсов набора; `--prompt vN` — замер
  версии, которая ещё не стала текущей.
- Починена сверка версии промпта с Symfony: тест искал Action по пути до переноса
  (`Application/` → `Application/AiCategorization/`, 13.11) и молча пропускался, в том числе в CI.
  Теперь пропуск — только без каталога `site/`.

#### Files changed
- `services/_contracts/ai-task/v1/schema.json`, `CHANGELOG.md` — modified
- `services/ai-service/src/ai_service/tasks/categorize_transactions/schemas.py`, `task.py` — modified
- `services/ai-service/src/ai_service/tasks/categorize_transactions/prompts/v5.md` — new
- `services/ai-service/src/ai_service/evals/compare.py`, `__main__.py` — modified
- `services/ai-service/tests/unit/test_contract.py`, `test_categorize_task.py`, `test_evals.py`,
  `test_symfony_prompt_version.py` — modified
- `services/ai-service/README.md`, `ARCHITECTURE.md` — modified

#### Definition of Done
- [x] Вход без `history` не меняется: ключа нет в том, что уходит модели.
- [x] История кейса в замере не содержит его самого, ловушек и другого направления.
- [x] Текущий промпт сервиса — v4; v5 доступен только через `--prompt`.

#### Checks
- baseline: `pytest -m "not evals" tests/unit` — 194 passed, 1 skipped.
- `pytest -m "not evals"` — 208 passed, 17 skipped (интеграционные без БД сервиса; в CI идут), 0 пропусков
  в `tests/unit`.
- 8 новых тестов красные до правки. Параметризованный тест ограничений `history` до правки был зелёным
  (поле отвергалось как неизвестное); проверен мутацией: `count >= 0` и снятые границы длины — 3 падения.
- `ruff check`, `ruff format --check`, `mypy` — чисто.
- `evals-compare --models stub/categorize --sets history/vumjoy --examples --history --prompt v5` — проходит
  на заглушке (219 кейсов, 0 сбоев пачек).

#### Internal review
- Итерация 1: BLOCKER 0, IMPORTANT 0. MINOR: порядок истории при равном числе приведён к боевому
  (свежее раньше) — исправлено.

#### Ревью на handoff
- Внешнее (Codex), IMPORTANT, исправлено: история в замере включала кейсы той же пачки — в проде они
  не разнесены; теперь история только из кейсов вне пачки (на `history/vumjoy` история остаётся у 206
  кейсов из 219 против 210).
- Внешнее и внутреннее, исправлено в документах: статья `history` вне справочника — не HTTP 422.
  `POST /internal/tasks` payload не проверяет, это делает воркер: задача `failed` с `invalid_payload`
  (так же для `examples`). Проверку до постановки в очередь не добавляли: это поведение всех задач.
- Внешнее, MINOR, исправлено: явный `"history": null` модель принимала, схема — нет.
- Внутреннее, IMPORTANT, исправлено: правило 7 промпта v5 — порог «не меньше трёх решений», приоритет
  над правилом 3 при общем назначении и над примерами того же контрагента, confidence ниже 0.8 при
  малом числе решений и при выборе по дате. Править v5 после замера нельзя: замер обесценится.
- Внутреннее, MINOR, исправлено: `--prompt` принимает только существующие версии (было — traceback);
  CHANGELOG контракта фиксирует уточнение описания `examples`; тест маскирования теперь различает
  наличие `count` в `mask_skip_keys` (проверено мутацией); порядок истории при равном числе покрыт.
- Итог после правок: `pytest -m "not evals" tests/unit` — 209 passed; `ruff`, `mypy` — чисто.
