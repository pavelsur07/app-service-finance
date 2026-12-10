### Stage 3: сайт шлёт историю, промпт v5 текущий — DONE

**Risk:** MEDIUM
**Stage base commit:** `a09db6611`
**Work items:** 3.1, 3.2, 3.3

#### What was done
- `CashCategorizationQuery::findCounterpartyHistoryFor` — одним запросом на пачку: до 3 статей, в
  которые люди компании относили того же контрагента в том же направлении за год
  (`CashCategorizationHistoryItem`). История считается один раз на пару «контрагент, направление»,
  а не на операцию: пачка из 50 операций одного контрагента не читает его операции 50 раз.
- `CashCategorizationPayloadMapper::payload(..., $history)` кладёт `history` в операцию; запись со
  статьёй вне справочника пачки отбрасывается, пустая история не передаётся.
- `PROMPT_VERSION` — `categorize_transactions/v5` у сайта и сервиса.

#### Files changed
- `site/src/Cash/Infrastructure/Query/CashCategorizationQuery.php` — modified
- `site/src/Cash/Application/DTO/CashCategorizationHistoryItem.php` — new
- `site/src/Cash/Application/Service/AiCategorization/CashCategorizationPayloadMapper.php` — modified
- `site/src/Cash/Application/AiCategorization/RequestCashAiCategorizationAction.php` — modified
- `site/tests/Integration/Cash/Application/CashAiCategorizationTest.php` — modified
- `services/ai-service/src/ai_service/tasks/categorize_transactions/task.py` — modified
- `services/ai-service/tests/unit/test_categorize_task.py` — modified
- `ARCHITECTURE.md` — modified

#### Definition of Done
- [x] История: только решения человека, то же направление, год, до 3 статей по убыванию числа.
- [x] Автоприменение ИИ входит в историю только после вердикта проверки.
- [x] Без контрагента ключа `history` нет; чужая компания по id операции получает пустой результат.
- [x] Версия v5 совпадает у сайта и сервиса (`test_symfony_prompt_version` выполняется, не пропускается).

#### Checks
- targeted: `phpunit tests/Integration/Cash/Application/CashAiCategorizationTest.php` — OK, 32 теста;
  4 новых красные до правки.
- module: `phpunit tests/Integration/Cash` — OK, 605 тестов, 2691 утверждение.
- `phpstan analyse src/Cash tests/Integration/Cash` — No errors; `php-cs-fixer --dry-run` — чисто.
- ai-service: `pytest -m "not evals" tests/unit` — 208 passed; `ruff`, `mypy` — чисто.

#### Ревью на handoff
- Внешнее (Codex), IMPORTANT, исправлено: лимит в три статьи применялся до отбора по справочнику пачки —
  три частые архивные статьи вытесняли активную. Запрос принимает `$categoryIds` и делит места только
  между ними.
- Внутреннее, MINOR, исправлено: тест истории покрывает удалённую операцию, перевод, разбивку на две
  статьи и порядок при равном числе решений (проверено мутацией: без условий тест красный).
- Итог после правок: `CashAiCategorizationTest` — OK, 32 теста, 124 утверждения.

#### Не проверено
- Время запроса истории на данных прода не замерено: чтение прода в этой точке было отклонено
  (режим разрешений). Запрос идёт по индексу `cash_transaction (counterparty_id)` и читает операции
  контрагента один раз на пачку; после деплоя — сверить длительность cron-прогона `:25`.

#### Окно деплоя
- Сайт обновляется раньше ai-service. Если cron `:25` попадёт между ними, «нет ответа» на v4 уйдут на
  сервис с текущим v4 и вернутся снова на v4 — второй переспрос, около 5 ₽ один раз. Не выкатывать в
  `:20–:35`; после деплоя сверить `prompt_version` первых ответов.

#### Эффект включения
- «Нет ответа» на v4 переспрашивается один раз (существующее правило): на проде таких строк 447,
  ожидаемый расход — около 5 ₽ по замеру 06.11 (1,2 ₽ на 100 операций).
