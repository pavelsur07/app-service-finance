### Stage 1: матчер — любая одна валюта, проверка и снятие связи — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `e15c146909d00252879c0ac09f00516583ec4709`
**Work items:** 1.1, 1.2

#### What was done
- `PaymentPlanMatcher`: валюта факта любая из `FiatCurrency`, план должен быть в той же валюте (`PaymentPlan::getCurrency()`), сумма — в минорных единицах этой валюты; RUB-правила без изменений.
- `releaseIfStale()` — проверка связи по тем же критериям под `FOR UPDATE` плана; `release()` — безусловное снятие. Оба: удалить сопоставление, PAID → PLANNED, `audit_log` (`paymentPlanMatch`, `paymentPlanStatus`).
- `SaveCashTransactionSplitsAction` снимает ложную связь через `release()` — план больше не остаётся «Оплачено» без факта.

#### Checks
- phpunit PaymentPlanMatcherTest|PaymentPlanMatchConcurrencyTest|SaveCashTransactionSplitsActionTest|CashTransactionActionsTest — OK 46/133
- PHPStan по изменённым файлам — No errors; CS — исправлен порядок use в тесте

#### Internal review
- 0 BLOCKER, 0 IMPORTANT. MINOR (исправлено): аудит не фиксировал возврат статуса плана — добавлен `paymentPlanStatus`.
- Блокировки: компания → операция → счёт (пересчёт) → план — тот же порядок, что при создании; календарь (`/change`) блокирует только планы.
