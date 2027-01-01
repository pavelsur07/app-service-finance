### Stage 2: очередь и автоматическое проведение — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `646f4b28c`

- `balance_accrual_sources` и триггеры `documents`, `document_operations`; `PostAccrualMessage` на `async_pipeline`.
- `ProcessAccrualAction`: создание, замена, сторно; `replaceCashPosting` обслуживает два источника.
- `AccrualSettings`: правила и месяц начала. `AccrualReconciliation`: полнота и передача прошлых документов по `digest`.
- Закрытие месяца: неразобранные начисления блокируют, себестоимость и ручная прибыль показываются.

Найдено на внутреннем ревью и исправлено:
- IMPORTANT: правка документа в ту же секунду, что и прежняя отметка, могла не попасть в очередь. Тест красный на старом триггере, зелёный на новом.
- IMPORTANT: CS-гейт Stage 1 упал в CI — локально использовался не тот конфиг (`.php-cs-fixer.dist.php` вместо `.php-cs-fixer.php`).

Ограничение для Stage 3: счета без права на минус не дают переехать оплате и начислению на другой счёт — операции ждут друг друга.

Checks: Integration и Functional Balance и Finance, Integration Payroll и Cash, Unit четырёх модулей, `MessengerRoutingTest`, `SchemaInSyncWithMigrationsTest` на чистой базе; PHPStan изменённых файлов, CS и strict_types всего проекта — OK.
Один раз под нагрузкой упал `CashFileDescriptionApplyTest::testDescriptionJobDefersWhileAnotherConnectionOwnsAccountLock`: он берёт блокировку сразу после закрытия соседнего соединения. Код не затронут задачей, повторы зелёные.
Общая локальная база `app_test` содержит миграции другой ветки, поэтому проверка схемы велась на отдельных базах.
