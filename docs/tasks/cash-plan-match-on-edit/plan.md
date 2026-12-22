# cash-plan-match-on-edit: сопоставление плана с фактом в любой одной валюте и при правке операции

Поручение Владельца (чат 21.12.2026): операция Anthropic 114 $ (Ориенбонк, USD) после правки
счёта и направления не закрыла план календаря. Решения Владельца:
1. Сопоставлять операцию с планом в той же валюте по тем же правилам, что RUB: направление,
   счёт (пустой у плана или тот же), дата ±1 день, сумма в пределах 5% плана. Без пересчёта
   курсов, разные валюты не сопоставляются.
2. Правка операции: подходящая связь сохраняется; переставшая подходить снимается, план
   возвращается в «Запланировано» (PLANNED), затем операция сопоставляется заново.

Класс — Large (финансовая логика календаря), один модуль Cash, без схемы и Messenger.

Baseline: `phpunit --filter 'PaymentPlanMatcherTest|PaymentPlanMatchConcurrencyTest|SaveCashTransactionSplitsActionTest|CashTransactionActionsTest'` — OK (41 tests, 117 assertions), pre-existing failures нет.

## Stage 1: матчер — любая одна валюта, проверка и снятие связи
Risk: HIGH-LOCAL (финансовая семантика)
stage_base_commit: e15c146909d00252879c0ac09f00516583ec4709
Definition of Done:
- USD/EUR/KZT-операция сопоставляется с планом той же валюты (план на счёте этой валюты или без счёта с этой валютой); разные валюты — нет; RUB без регрессий.
- `PaymentPlanMatcher::releaseIfStale()` под `FOR UPDATE` плана снимает связь, переставшую подходить по тем же критериям, план PAID → PLANNED, запись `audit_log`.
- Правка разбивки (`SaveCashTransactionSplitsAction`) снимает связь через тот же путь — план больше не остаётся «Оплачено» без факта.
- Тесты: валюты (совпадает / не совпадает), снятие связи со статусом.
Work items:
- 1.1 — валюта в матчере
- 1.2 — releaseIfStale / release, разбивка через release
Stage checks:
- PHPUnit Cash PaymentPlan + SaveCashTransactionSplitsActionTest, PHPStan/CS изменённых файлов
Reviewer focus:
- блокировки (порядок: компания → операция → счёт → план), возврат статуса, IDOR

## Stage 2: правка операции пересопоставляет
Risk: HIGH-LOCAL
stage_base_commit: <после Stage 1>
Definition of Done:
- `UpdateCashTransactionAction` (не batch) после пересчёта остатков: `releaseIfStale()` → flush → `matchForTransaction()` → flush, в той же транзакции.
- Регрессия случая Владельца: приход RUB → правка в расход USD на счёте плана → план PAID и связан.
- Правка, не ломающая связь (описание), связь и PAID сохраняет; ломающая (направление) — снимает и возвращает PLANNED; сумма вне 5% при другом подходящем плане — перепривязка.
- ARCHITECTURE.md (Cash: плановые платежи), docs/architecture/changelog.md.
- Исключено: batch-разнесение (`AssignCashTransactionsAction` не меняет сумму/направление/счёт), удаление операции (FOLLOW-UP), пересчёт курсов.
Work items:
- 2.1 — UpdateCashTransactionAction
- 2.2 — документация
Stage checks:
- тесты Cash Application/Service, PHPStan/CS
Reviewer focus:
- одна транзакция сценария, повторный flush только перед чтением из БД, нет потери связи при откате
