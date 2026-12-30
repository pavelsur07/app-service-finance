# Штрафы Ozon в ОПиУ

База 2aeabcc23. Baseline в site-php-cli — vendor/bin/phpunit tests/Unit/Marketplace/Infrastructure/Provider/DefaultCostMappingYamlProviderTest.php tests/Integration/MarketplacePlProjection/SyncTemplateTest.php, 15 тестов и 145 проверок прошли. Сверены DefaultCostMapping, SyncTemplateAction, PLSnapshotBuilder и миграции Marketplace. Ноябрь и декабрь 2026 только для трёх согласованных кабинетов. Операции WB и неработающей компании не переносим.

## Stage 1. Автоматическая классификация
HIGH-LOCAL, stage_base_commit 2aeabcc23. 1.1 — проверить все штрафные коды каталога и изменить YAML. 1.2 — правило Ozon для будущих периодов с 01.01.2027, сохранить старый результат для прошлых лет. Ноябрь и декабрь подключаются точечно на Stage 2. Приёмка — штрафы идут в OPEX_WH_PENALTIES, прочие удержания и WB без изменений, ручные правила сохранены. Тесты Marketplace и MarketplacePlProjection, CS и PHPStan. Фокус — границы дат и идемпотентность.

## Stage 2. Перенос в существующих компаниях
HIGH-LOCAL. 2.1 — тесты реальной БД и миграция настроек по точному списку подключений. 2.2 — переместить только проверенные операции и их вклад в дневной регистр и существующие месячные снимки. Приёмка — равенство сумм до и после, контроль сторно, изоляции и повторного запуска, закрытые документы не переоткрываются. Проверить на локальной БД, полные гейты и ревью. Выпуск с backup и отдельным подтверждением миграции.
stage_base_commit fa8b2981c
