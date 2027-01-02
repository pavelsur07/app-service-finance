# cash-next-1-accounts — счета и остатки

База origin/master 540381bce. Исходные материалы из origin/docs/cash-next 2ac2868e7. Просмотрены 17 снимков. Образцы — список сделок, переводы Cash, отчёт остатков и его пересчёт.

Baseline — `docker compose run --rm --no-deps -T site-php-cli vendor/bin/phpunit tests/Functional/Cash/Api/AccountBalancesApiTest.php` прошёл, 12 тестов, 63 проверки.

## Контракт API до реализации

Префикс /api/cash, имена api_cash_*. R и W означают FINANCE_READ и FINANCE_WRITE активной компании. W требует X-CSRF-Token для cash_api. OpenAPI описывает поля snake_case. Деньги строками, даты YYYY-MM-DD, today по Москве. Общие ошибки error.code и error.message, 403 при отказе в доступе или cash_invalid_csrf, 404 для неверного либо чужого id, 422 validation_failed с ошибками полей.

|Метод и путь|Право|Вход|Выход и доменные ошибки|
|---|---|---|---|
|GET /accounts|R|без параметров|MoneyAccountsResponse с today, accounts всех статусов, итогами по валютам|
|POST /accounts|W|SaveMoneyAccountRequest|MoneyAccountSavedResponse с id|
|PUT /accounts/{id}|W|SaveMoneyAccountRequest|MoneyAccountSavedResponse, 422 при смене валюты|
|POST /accounts/{id}/close|W|без тела|MoneyAccountStatusResponse с id и closed, 422 account_not_empty с суммой либо account_bank_connected|
|POST /accounts/{id}/reopen|W|без тела|MoneyAccountStatusResponse|
|GET /account-balances|R|AccountBalancesPeriodRequest, from и to|AccountBalancesResponse, расширение ниже|
|GET /account-balances/{id}/daily|R|тот же период|AccountDailyBalancesResponse с id, реквизитами, days из date и closing|
|GET /account-balances/export|R|тот же период|XLSX из той же выборки и итогов|
|POST /account-balances/recalculate|W|прежний период|существующий контракт без изменений|

SaveMoneyAccountRequest содержит name, type, currency, opening_balance, opening_balance_date, minimum_safe_balance, is_default. Реквизиты по типу — account_number, bic, bank_name, corr_account, существующий iban либо location, responsible_person либо provider, wallet_id. Неизменённые старые номера допускаются. Пустой минимум равен 0.00. Чтение дополнительно даёт id, balance, closed, bank_connected, can_change_currency. Банковская авторизация исключена. В CashTransactionFormResponse.accounts добавляется is_default.

Сохранить period, recalc_from, currencies, total, accounts и все их поля. Добавить today, в строки type, last_digits, closed, minimum_safe_balance, last_operation_date, transfer_inflow, transfer_outflow, серверные признаки предупреждений. Обороты строки с переводами. В total обороты без внутренних переводов, отдельно входящие и исходящие переводы в валюте каждой стороны. Переводы за границы компании остаются в оборотах. Точная сверка требует решения ниже.

## Действующие экраны

- /accounts/ — добавить, редактировать, название, тип, валюта, страницы и размер страницы, «Счета ещё не добавлены». Поиска и вкладок пока нет.
- /accounts/new и /accounts/{id}/edit — назад, отменить, создать или сохранить. Банк, касса, кошелёк, крипто-кошелёк. Название для операций и отчётов, банковский номер, валюта, сумма и дата начального сальдо с пояснением, флажок и метка основного с подсказкой об одном счёте. Общие и полевые ошибки формы, включая «Дата ввода не может быть позже сегодняшнего дня.»
- /finance/reports/account-balances-structured — from/to с начала месяца по сегодня, PeriodFilter, восстановление неверных границ и перестановка обратных. Число счетов, итоги на конец, группы валют, начало, приход, расход, конец. Ссылка в операции с dateFrom, dateTo, accountId. Загрузка, «Нет активных счетов», «Добавьте счёт или кассу, чтобы видеть остатки.», ошибка сервера и «Повторить».
- initial_balance объясняет сумму и дату ввода, before_opening объясняет исключение ранних операций, mismatch показывает разницу и «Пересчитать» с охватом отчёта. Общий «Пересчёт» использует recalc_from. Диалог всех счетов поясняет неизменность операций, позволяет сменить обе даты, отменить, подтвердить. «Проверьте границы периода.», «Пересчитываем…», причина сервера или «Не удалось пересчитать остатки.», закрываемое «Остатки пересчитаны по операциям.».

## Где читают закрытый счёт

|Путь|Сейчас и требуемое поведение|
|---|---|
|MoneyAccountRepository.listQuery, findByFilters|Список компании сохраняет оба статуса. active=null сохраняет историю, true исключает закрытые. Не менять глобально.|
|CashTransactionType, фильтры операций|findBy по компании предлагает все. Ограничить новый выбор, сохранить старую ссылку при просмотре и правке, фильтр истории оставить полным. Проверка записи под блокировкой.|
|CashTransferType, CashTransferGuard, CashTransferPage|Активные для нового перевода, чтение прошлого по id. Проверить гонку записи.|
|AccountBalancesReportBuilder, Finance ReportAccountBalancesController|Сейчас активные. Учитывать исторические остатки и обороты закрытых. ReportTransactionsStatement и ReportCashflowOpsCheck уже читают оба статуса.|
|CashFacade.listMoneyAccounts, Balance|activeOnly зависит от вызова. Сверка и история видят все, подбор активных и текущие KPI ограничены.|
|Автоправила|PreviewCashAutoRuleRunAction и CashAutoRuleApplyPageController читают все, CashTransactionAutoRuleCandidateQuery ограничивает is_active. Правила не менять.|
|Импорт файлов и клиент-банк|Проверить выбор по номеру, сохранённую сессию и отложенную запись по id. Закрытый исключить при выборе и записи.|
|1С:Предприятие|SetBankAccountLinkAction и ImportStatementsAction вызывают lockAvailableStatementTarget с isActive. Старую связь не удалять.|
|BankSync|LinkBankAccountAction и SyncBankConnectionHandler используют getStatementImportAccount, неактивный даёт null. bank_api_source блокирует закрытие.|
|План платежей|MonthFillAction использует active=true. Существующие планы и история остаются, новые операции по плану требуют активного счёта.|
|Telegram|TelegramWebhookController выбирает по компании без проверки активности, в ClientBinding сохраняется id. Исключить закрытый при выборе для записи, проверять старую привязку. SendTelegramReportsCommand запрашивает activeOnly.|
|MCP|ExternalCashReadQuery ограничивает справочник is_active. PaymentIntakeAction проверяет активность, карточка черновика показывает статус.|

## Расхождения и решение владельца

- В приложении нет отправителя bank_provider, bank_external_account_id, bank_auth в старую форму. Тест MoneyAccountNewControllerTest проверяет отсутствие полей. Удалить обработчик вместе с POST, оставить отдельный BankSync. Валюта после сохранения неизменяема по контракту Cash. SaveMoneyAccountAction сейчас пересчитывает при любом сохранении.
- Макет не задаёт дату закрытия в модели. Следовать TASK.md для подписей банка, БИК, итогов по валютам и отсутствия даты закрытия.
- STOP §3.4.1. При переводе 9000 RUB в 100 USD без других операций внешние обороты нулевые, остатки меняются на −9000 RUB и +100 USD. Даже без переводов AccountBalancesApiTest::testInitialBalanceInsidePeriodIsExplained даёт 0 + 30 − 0 и конец 530. Безусловное равенство из приёмки несовместимо с этими данными. Предложение на согласование — сверять конец с началом плюс внешние поступления минус внешние списания плюс входящие переводы минус исходящие. Разницу с регистром объяснять прежними причинами, не корректировать обороты. Простое равенство проверять при нулевом сальдо переводов и отсутствии расхождений.

## Stage 1 — API счетов

HIGH-LOCAL. stage_base_commit записать после решения перед 1.1.
1.1 Красные тесты и DTO, OpenAPI, список и сохранение. 1.2 Закрытие, открытие, основной, защита записи и пересчёта. 1.3 Проверка потребителей, документация.
Готово при равенстве остатков на сегодня, одном основном после назначения, защите от гонки и проверках успешного запроса, чужой компании, прав, валидации, CSRF. PHPUnit Cash и затронутые модули, точечные PHPStan и CS. Ревью блокировок, IDOR, секретов.

## Stage 2 — интерфейс счетов

MEDIUM. Базу записать перед 2.1.
2.1 Тесты, общий cash.css vf-cx-*, список и URL. 2.2 Диалоги, проверки, подстановка единственного основного только в новую операцию. 2.3 Оболочки с прежними маршрутами, удалить profile/money_account, старые POST, MoneyAccountType формы, старые CSS и JS после проверки ссылок.
Готово при всех состояниях CashAccountsNext, сохранении ввода, клавиатуры и режима чтения. Vitest, ESLint, tsc, Twig, функциональные тесты страниц. Ревью фокуса, прав, отсутствия двойной отправки.

## Stage 3 — отчёт и Excel

HIGH-LOCAL. Базу записать перед 3.1.
3.1 Тесты периодов, переводов, закрытия, DTO и запросы. 3.2 Дневной регистр, экспорт, OpenAPI и архитектура.
Готово при совпадении Excel и API, сохранении истории и причин расхождения, проверках маршрутов как в Stage 1. PHPUnit Cash и Finance, PHPStan и CS. Ревью сверки по валютам, точности и количества запросов.

## Stage 4 — интерфейс отчёта

MEDIUM. Базу записать перед 4.1.
4.1 Тесты, периоды, валюты, группы, скрытые строки и предупреждения. 4.2 Карточка с графиком и текстовой сводкой, переходы, меню и экспорт.
Готово при всех состояниях AccountBalancesNext, корректных датах ссылок, доступной навигации и отсутствии прокрутки страницы вбок. Vitest, ESLint, tsc и браузер.

Каждый этап завершить проверкой полного diff, отчётом и обновлением одного Draft PR. Внешнее ревью по §7.2. На handoff полные гейты §5, Twig, lint, typecheck, test:unit, build, api:types:check, независимые ревью. В handoff.md отразить все снимки и отличия, Tab, Enter, Escape, 1920, 1280, 1024, 768 и 390 px.
