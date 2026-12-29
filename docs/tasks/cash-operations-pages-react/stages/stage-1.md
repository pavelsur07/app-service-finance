# Stage 1: JSON API — отчёт

Сделано: `GET /api/cash/transactions/{audit,deleted}`, `GET|POST /api/cash/auto-rule-runs`,
`GET /api/cash/auto-rule-runs/{id}`, `POST …/{id}/confirm`; TS-типы перегенерированы.
Действия `PreviewCashAutoRuleRunAction` и `EnqueueCashAutoRulesAction` не менялись.

- «Удалённые»: счёт и контрагент — в запросе страницы, вторичный порядок по id (пачка удаляется в одну секунду).
- Чужой неподтверждённый предпросмотр — 404; подтверждение чужого — 422 с прежним текстом страницы.
- Сбой очереди — 503 `auto_rule_run_dispatch_failed`, `confirmed_at` откатывается (тест).

Проверки: новые тесты красные до кода (404), затем 8/8; phpunit Cash и гейты — 2226 тестов, 13761 проверка;
phpstan и php-cs-fixer изменённых файлов — чисто.
Ревью: BLOCKER 0, IMPORTANT 0.
FOLLOW-UP: `cash_auto_rule_run.confirmed_at` — TIMESTAMP без зоны, его пишет `CURRENT_TIMESTAMP` БД. Если зона сеанса
БД не Europe/Moscow, время запуска показывается со сдвигом; так было и в Twig, не проверено.
