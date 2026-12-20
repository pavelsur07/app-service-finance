База a765bba77. PHPUnit PaymentPlan и API 48/204 OK. Stage 1 DoD plan.md §1. Схема ДДС varchar(3), scale 2, USDT как код в ней не помещается.
1.1 Валютная серия без счёта ошибочно попадала в RUB. После миграции и изоляции тест 1/4 прошёл. 1.2 Сохранение, отмена и повтор, matcher ограничен RUB.
Stage 1 завершён. Cash 1666/9257, SchemaInSync OK. Далее 2.1.
