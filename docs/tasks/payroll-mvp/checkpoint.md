Stage 1.1, база 2b69cbdac. Baseline Finance green. Следующий шаг — тест расчёта.
1.1 завершён. Далее 2.1, проверять Payroll и миграцию.
Stage 2.1, stage_base_commit 7cb56bbed. Тест жизненного цикла.
2.1 Схема и версии готовы, миграция test успешна. После прогрева SchemaInSync показывает только прежнее имя индекса cash_refund. Далее 2.2 Finance.
2.2 завершён. Claude 0/3 исправлено, см. stage-2. Далее 3.1 — доступ и страницы.
Stage 3.1, stage_base_commit 6e5a03859. HTTP доступ, CSRF, сотрудники, ведомость.
3.1 HTTP-сценарий прошёл, 11/31 включая отказ без CSRF и finance-only. 3.2 — интерфейс и smoke.
3.2 завершён, smoke и UI gates прошли. Далее handoff.
