База fcb857d9e, feat/deals-amendments. До изменений docker exec refund-cli php bin/phpunit tests/Unit/Deals tests/Functional/Deals — 217 тестов, 1461 проверка. Stage 1, работа 1.1.
1.1 Тест истории сначала упал из-за отсутствия AmendmentHistory. Добавлены ключ повтора, версия, дата и снимки данных. 1.2 Схема отдельной таблицы.
1.2 Проверены up/down/up и остановка отката при наличии истории. Stage 1 завершён. Далее команда и API под блокировкой DealManager.
