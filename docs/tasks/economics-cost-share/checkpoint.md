Stage 1, база 5b332990. До правок PHPUnit MarketplaceEconomics Unit 43, Functional 42, Vitest sku-economics 29 зелёные. Из-за прав кеша запускать docker exec -u 1001 sku-cost-check и Vitest --configLoader runner. Далее 1.1.
1.1 и Stage 1 завершены. 86 тестов, CS и PHPStan зелёные. Далее типы и React.
Stage 2, база 0a35a8256. Критерии — план 2.1.
2.1 и Stage 2 выполнены. Далее полная приёмка и ревью.
Ревью — уточнены подсказка и PHPDoc, добавлены проверки самовыкупов (90 и 25,71), тест прошёл. Полная сборка острова проверена в Chromium с тестовым API. site-accept остановился на лимите PHPStan 2 ГБ, гейты запущены отдельно с лимитом 4 ГБ.
