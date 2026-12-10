# ai-task — CHANGELOG

## v1.5.0 (2026-12-10)

`categorize_payload.operations[].history` — необязательная история контрагента: до 3 статей,
в которые люди компании относили его в том же направлении (`category_id`, `count`,
`last_date`), по убыванию `count`. `category_id` — из `categories`; иначе, как и при любом
несоответствии payload схеме задачи, задача завершается `failed` с `invalid_payload`. Изменение
аддитивное: payload без поля валиден, producer без поля работает как раньше
(`docs/tasks/cash-categorization-memory`).

Описание `categorize_payload.examples` уточнено, форма не менялась: примером теперь может быть и
подсказка ИИ, которую подтвердил человек (раньше — только человек или автоправило).

## v1.4.0 (2026-11-27)

Добавлены `store_account_suggest_payload` / `store_account_suggest_output` — задача
`moysklad_store_account_suggest` (предложение счёта Баланса складу МойСклад,
`docs/tasks/moysklad-store-account-suggest`). Конверты не менялись: изменение аддитивное.

## v1.3.0 (2026-11-14)

Добавлены `source_type_draft_payload` / `source_type_draft_output` — задача
`marketplace_source_type_draft` (черновик решения по новому коду маркетплейса для
администратора платформы, этап 4.3 `marketplace-profit-pipeline`). Конверты не
менялись: изменение аддитивное.

## v1.2.0 (2026-11-08)

`categorize_payload.categories[].description` — необязательное описание статьи
(«что входит и почему», до 500 символов). Изменение аддитивное: payload без поля
валиден, producer без поля работает как раньше.

## v1.1.0 (2026-10-30)

Добавлены `categorize_payload` / `categorize_output` — задача
`categorize_transactions` (подсказка статьи ДДС, этап 2). Конверты не менялись:
изменение аддитивное.

## v1.0.0 (2026-10-30)

Первая версия: конверты API задач ai-service — постановка с `Idempotency-Key`,
статус, результат, страница результатов с курсором, ack. Диагностическая
задача `echo`. Producer результатов — `services/ai-service`; consumer —
шлюз Symfony (`ServiceGateway`). Этап 1 ТЗ `docs/tasks/ai/`.
