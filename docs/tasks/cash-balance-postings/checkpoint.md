## Current checkpoint
**Phase** Stage 1, 1.2 настройки и права.
**Status** implementing.
**Stage base commit** 04edeee183ec43472dd9da55608dbce0fe73ebf7

### Completed
- Подготовлены план и расчёт строк по явно выбранным счетам, без записи и подключения к журналу.
- CashTransactionsChanged передаёт только компанию после записи. Для финансовых последствий нужен outbox внутри транзакции.
- Для денежных остатков использовать CashFacade::getClosingBalancesUpToDate, для прав проверить BalanceAccess::lockForDelegatedMutation.

### Checks and baseline
- Docker site-php-cli, PHP 8.4.27. PHPUnit tests/Unit/Balance tests/Unit/Cash до правок 638/638. CashPostingLinesTest без реализации 3 errors и 3 failures. После реализации 644/644, 1887 проверок. PHPStan и PHP CS Fixer по двум файлам без замечаний.

### Review status
- Самопроверка 1.1, открытых замечаний нет. Stage и внешнее ревью впереди.

### Exact next action
Оба решения приняты и занесены в plan.md. Проверить правила и предпросмотр.

### Files to inspect first on resume
- site/src/Balance/Security/BalanceAccess.php
- site/src/Balance/Application/BalanceLedgerService.php
- site/src/Cash/Facade/CashFacade.php
- site/src/Cash/Domain/Event/CashTransactionsChanged.php

1.2 — настройки в книге с ревизией, проверкой manage и аудитом. Два теста правил были красными до реализации. Миграция в test прошла. 1.3 — добавлена выборка Cash и предварительный расчёт. Проверяем модуль.
Stage 1 завершён. 1599 тестов, затем проверки исправлений. Внешнее ревью — см. stages/stage-1.md. Далее 2.1 очередь.
Stage 2 база 169d579e0. 2.1 красный тест таблицы очереди, после миграции схема и routing прошли. 2.2 и 2.3 тесты сторно, повтора, отката и удаления сработали. Добавлена проверка утраты владельца.
Stage 2 завершён. Проверки в stages/stage-2.md.
3.1 и 3.2 — настройки и просмотр готовы. Тест создания отдельного счёта, навигации и CSRF прошёл.
Stage 3 завершён. Проверки в stages/stage-3.md.
4.1–4.3 готовы, проверены первый день, изменение после просмотра, повтор и закрытие.
Stage 4 завершён. Проверки в stages/stage-4.md.
5.1 и 5.2 — проверен перевод, описан пилот. Далее полные гейты и ревью.
Stage 5 завершён. Проверки в stages/stage-5.md.
Handoff. Независимое внутреннее ревью 0 BLOCKER, 3 IMPORTANT. Воспроизведены и исправлены перенос на будущую дату, отмена удаленного платежа после переоткрытия и несопоставленные счета книги. Три регрессионных теста красные до и 30 проверок зелёные после. Первый site-accept прерван для этих исправлений, запущена приёмка исправленного дерева.
