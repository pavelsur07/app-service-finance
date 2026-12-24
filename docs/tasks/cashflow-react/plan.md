# Отчёт ДДС на React
База 666c6ca4b. В контейнере PHP 8.4 php bin/phpunit tests/Functional/Finance/CashflowReportCurrencyTablesTest.php — 3/3. PHP хоста 8.3 несовместим.
Сравнение с cash_transactions_page, documents-list и общим PeriodFilter дашборда.

## Stage 1
MEDIUM, stage_base_commit 666c6ca4b. Подготовить и проверить модель фильтров URL. 1.1 — тесты, 1.2 — сборка адреса. Приёмка и ревью через Vitest и eslint, включая пустой выбор, старый ЦФО и сверку.
## Stage 3
MEDIUM. 3.1 — заменить панель на React с компонентами операций. 3.2 — интегрировать таблицу и проверить страницу. Приёмка — период, группировка, проекты и ЦФО, режим валют, ссылки, экспорт, дерево и узкий экран. Проверки Vitest, lint, typecheck, build, Twig, PHPUnit, браузер. Ревью изоляции данных, доступности и совпадения сумм. Расчёты и API вне задачи.
stage_base_commit Stage 2 fd2dd4fda
## Stage 2
MEDIUM. 2.1 — подготовить строки основной таблицы из готового результата в контроллере. Проверить PHPUnit на данных валют и ссылки. Ревью округления и отсутствия сущностей в props.
