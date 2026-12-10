# cash-categorization-memory — handoff

**Branch:** `feat/cash-categorization-history` · **PR:** https://github.com/pavelsur07/app-service-finance/pull/3209 · **CI:** см. PR
**Первый PR:** https://github.com/pavelsur07/app-service-finance/pull/3208 — влит 10.12.2026 (`1f7c5e947`), на проде с 15:04 МСК (прогон деплоя 48538977122, ai-service пересоздан и healthy)

## Summary of stages
- Stage 1 — примеры ИИ-категоризации берутся из решений компании: принятая человеком подсказка ИИ —
  пример; автоприменённая — только после правки человеком или вердикта проверки; у того же контрагента
  решение человека раньше автоправила. (#3208)
- Stage 2 — ai-service принимает историю контрагента (`ai-task` v1.5.0), промпт v5 лежит файлом,
  текущим остаётся v4; `evals-compare --history --prompt v5`. (#3208)
- Stage 3 — сайт шлёт историю контрагента, промпт v5 текущий у сайта и сервиса. (#3209)

## Почему два PR
В деплое сайт обновляется раньше ai-service, а сервис отвергает неизвестные поля: пачки с `history`
падали бы до обновления сервиса. Поэтому сначала сервис учится принимать поле (#3208), затем сайт
начинает его слать (#3209). Между ними — замер v5 против v4 на живых моделях.

## Files changed
- `site/src/Cash/Infrastructure/Query/CashCategorizationQuery.php` — отбор примеров (#3208), история (#3209)
- `site/src/Cash/Application/Service/AiCategorization/CashCategorizationPayloadMapper.php`,
  `site/src/Cash/Application/AiCategorization/RequestCashAiCategorizationAction.php`,
  `site/src/Cash/Application/DTO/CashCategorizationHistoryItem.php` — #3209
- `site/tests/Integration/Cash/Application/CashAiCategorizationTest.php`
- `services/_contracts/ai-task/v1/schema.json`, `CHANGELOG.md`
- `services/ai-service/src/ai_service/tasks/categorize_transactions/{schemas.py,task.py,prompts/v5.md}`
- `services/ai-service/src/ai_service/evals/compare.py`, `__main__.py`, `README.md`
- `services/ai-service/tests/unit/{test_contract,test_categorize_task,test_evals,test_symfony_prompt_version}.py`
- `ARCHITECTURE.md`, `docs/tasks/cash-categorization-memory/`

## Migrations
- нет

## Public API / contract changes
- `ai-task` v1.5.0: необязательное `categorize_payload.operations[].history` (`category_id`, `count`,
  `last_date`; 1–3 записи). Аддитивно: вход без поля не меняется. Статья вне справочника — задача
  `failed` с `invalid_payload` (payload проверяет воркер, не HTTP).
- Описание `examples` уточнено: примером может быть подсказка ИИ, подтверждённая человеком.

## Checks
Гейты сняты на итоговом состоянии (`feat/cash-categorization-history`, надмножество #3208), 10.12.2026:
- PHPStan, весь проект, level 8 — No errors (один процесс, лимит 2 ГБ, чистый кеш).
- `php-cs-fixer --dry-run` по `.php-cs-fixer.php`, без кеша — 0 из 4851 файла.
- `declare(strict_types=1)` — 0 из 4851.
- `phpunit --testsuite unit` — OK, 5271 тест, 30172 утверждения.
- `phpunit` (весь набор) — OK, 10356 тестов, 60275 утверждений (18 мин).
- `CashAiCategorizationTest` — 28 тестов на #3208, 32 на #3209; новые тесты красные до правок.
- ai-service: `pytest -m "not evals"` — 209 passed, 17 skipped (интеграционные без БД сервиса, идут в
  CI); `ruff check`, `ruff format --check`, `mypy` — чисто.
- Мутационные проверки: ограничения `history` в модели; `count` в `mask_skip_keys`; условия «не
  удалена, не перевод, одна разбивка» в запросе истории — тесты краснеют.
- `evals-compare --models stub/categorize … --examples --history --prompt v5` — проходит на заглушке.

Локальная оговорка: первый полный прогон PHPStan показал ошибку в `PruneRawRecordsLockingTest.php`,
которого задача не касается. Причина — кеш, испорченный прерванным прогоном: на чистом кеше ошибки нет
ни на этом дереве, ни на дереве без правок задачи.

## Reviews
- internal: по этапам — 1 итерация на этап; финальное в свежей сессии — BLOCKER 0, IMPORTANT 3,
  все закрыты: правка по находке внешнего ревью стояла на ложной посылке — откатана (см. rejected);
  правило истории в промпте v5 — порог в три решения и приоритеты; правки по ревью разложены по
  веткам двух PR. MINOR исправлены: CHANGELOG про `examples`, `--prompt` с неверной версией,
  пробелы в тестах истории, устаревший checkpoint.
- external: Codex, 1 раунд — BLOCKER 0, IMPORTANT 4, MINOR 1. Исправлены 3 IMPORTANT и MINOR: история в
  замере включала кейсы своей пачки; документы обещали HTTP 422; лимит истории применялся до отбора по
  справочнику; явный `history: null`. «fixed without re-run».
- rejected with reason: «правка любого поля после автоприменения ИИ делает разбивку ручной» —
  `CashTransaction::replaceSplits` сохраняет `source`, пока статья та же
  (`CashTransactionSplitSynchronizerTest::testSourceSurvivesAmountOnlyChange`).
- не сделано по предложению ревьюера: проверка payload до постановки в очередь (422) — так устроены
  все задачи ai-service, исправлены документы.

## Деплой #3208
- CI на PR — все проверки зелёные. Первый проход деплойного прогона на master упал до выкатки на
  нестабильном e2e-тесте вёрстки SPA (`apps/account/tests/components/layout.spec.ts:106`, сравнение
  ширины `129.90625` и `129`); фронтенд в выпуске не менялся, перезапуск job'а прошёл.
- После выкатки: `ai-service` и `ai-service-worker` пересозданы, API healthy.
- Задачи `cash_categorization_task` живут только до ответа, поэтому примеры в уже отправленных
  запросах по БД не проверить; проверка — отсутствие новых `failed` после ежечасного запуска.

## Risks, limitations, follow-ups
- Нестабильный e2e-тест вёрстки SPA может снова остановить деплой до выкатки — чинить отдельно.
- Замер v5 против v4 на живых моделях не выполнен: модели отвечают только через шлюз с app-сервера.
  Запускает Владелец после деплоя #3208 (команды ниже). #3209 сливать, только если v5 с историей не
  хуже v4, а v5 без истории не просел.
- История в замере чище боевой (набор — последние операции по статьям): замер показывает, умеет ли
  модель пользоваться историей, а не точность на проде.
- Время запроса истории на данных прода не замерено (чтение прода в этой точке было отклонено
  режимом разрешений). После деплоя #3209 сверить длительность ежечасного запуска.
- #3209 не выкатывать в `:20–:35`: при попадании ежечасного запуска между обновлением сайта и
  сервиса «нет ответа» переспросятся дважды (около 5 ₽, один раз).
- После #3209 «нет ответа» на v4 (447 строк на проде) переспрашиваются один раз, около 5 ₽.
- 791 ожидающая подсказка на v4 не пересчитывается: пользователи видят прежние ответы.
- Follow-up: примеры с архивной статьёй по-прежнему занимают места до лимита (было до задачи);
  стойкое расхождение версий промпта сайта и сервиса переспрашивает «нет ответа» каждый час.

## Отклонения от утверждённого объёма этапа 1
Замер прода 10.12 (`measurements/before.md`) изменил четыре пункта предложения:
- «Статья без ИИ по однозначной истории контрагента» не сделана: правило «3 решения, 80 %» по всем
  решениям верно в 80 % случаев (у одной компании 61 %), по ручным — в 94 %. Историю получает модель,
  решение без ИИ отложено в этап 3 («самостоятельность по заслугам»).
- Принятая человеком подсказка ИИ считается решением человека (в предложении была «не проверена»):
  иначе новые компании не доучиваются — у них почти все ручные статьи приняты из подсказок.
- «Исправления после ИИ теряются» — дыра была в коде, в данных таких случаев 0. Закрыта.
- Тип контрагента в запрос не добавлен: он почти всегда читается из названия. Описания статей у
  большинства компаний с ИИ заполнены — предположение о пустых описаниях не подтвердилось.

## Замер после деплоя #3208
```bash
ssh vf-prod 'docker exec ai-service python -m ai_service evals-compare --sets history/vumjoy --examples'
ssh vf-prod 'docker exec ai-service python -m ai_service evals-compare --sets history/vumjoy --examples --history --prompt v5'
ssh vf-prod 'docker exec ai-service python -m ai_service evals-compare --sets history/vumjoy --examples --prompt v5'
```
Первый — как сейчас (v4), второй — v5 с историей, третий — v5 без истории.

## Owner decision
#3208 одобрен и влит («merge and deploy #3208», 10.12.2026). #3209 — после замера выше: сливается,
если v5 с историей не хуже v4, а v5 без истории не просел.

Ready after the measurement: PR #3209 "feat(cash): история контрагента в запросе ИИ-категоризации, промпт v5" — merge into master with automatic production deploy?
Reply: "merge and deploy #3209"
