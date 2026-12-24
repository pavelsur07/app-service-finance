# Связь возврата с операцией ДДС

База 61467ca724854b7fc0cf638b96f1cb6276a668d6. До изменений прошли php bin/phpunit tests/Unit/Cash/Application/Service/AutoRule/CashAutoRuleApplicationPlannerTest.php (5) и CashTransactionActionsApiTest::testApplyReportsSkippedCategoryAndDoesNotConfirmEmptyPlan (1).

## Stage 1
HIGH-LOCAL. stage_base_commit 61467ca724854b7fc0cf638b96f1cb6276a668d6.
1.1 Тесты, миграция и подбор. 1.2 Подтверждение и отмена.
Готово, когда обе стороны доступны в своей компании, повтор безопасен, сумма возвратов ограничена исходной операцией, изменение реквизитов снимает связь. Проверить Cash, линтер и PHPStan. Ревью изоляции, блокировок и закрытия периода. Без пересчёта ОПиУ или изменений выписки.

## Stage 2
MEDIUM. 2.1 Карточка и переход из списка с тестами. 2.2 Проверка интерфейса и документации.
Готово, когда пользователь выбирает платёж, видит возвраты и остаток, может отменить связь. Проверить права, CSRF, Twig, React, итоговые гейты и ревью. Отдельно проверить пустую выдачу.
stage_base_commit f4787c957e854cf43e4ffe856906ecb9e68e166c. Базовый TransactionRow.test.ts 4/4.
