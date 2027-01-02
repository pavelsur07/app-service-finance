# План и карта записи

База origin/master 736ede402. Образцы Deals DealPlanning, SaleBreakdown, PayrollQuery. Единственный источник решения CompanyFacade::allocationProjects. Baseline до правок CashTransactionResponsibilityCenterApiTest, CashAutoRuleFormApiTest, DocumentCardApiTest — 43 теста, 521 проверка.

## Stage 1 HIGH-LOCAL. ДДС и ОПиУ

1.1. Создание через POST /api/cash/transactions и CreateCashTransactionByKeyAction, партнёра AddPartnerTransactionAction и Telegram CashFacade::createTransaction попадает в AddCashTransactionAction. Черновики MCP через PaymentIntakeAction::validateReferences и повторно при подтверждении. CashTransactionResponsibilityCenterResolver проверяет явный проект и действующую пару. Правка PUT через UpdateCashTransactionAction, массовое назначение /assign и обратное назначение через AssignCashTransactionsAction. Прежний проект по id той же записи допустим. Отмена на другой проект группы не должна его назначить заново. Снятие пары и действия со статьёй и контрагентом сохраняются.
1.2. SaveCashTransactionSplitsAction, CashAssignmentWriter, undo и подсказки статей не содержат записи проекта. Регрессия на сохранность аналитики. CashFileImportService, ClientBank1CImportService, ImportBankStatementDayAction (включая 1С и банк), CreateCashTransferAction используют resolveForCreate(null, null) и findGeneralPair. Входного проекта строки нет. Не прерывать пакет, проверять позднее применение правила отдельно.
1.3. Создание, копия и правка шапки и строк ОПиУ через CreateDocumentController и UpdateDocumentController, FinanceDocumentResponsibilityCenterNormalizer после наследования и существующих значений по умолчанию. Снимки по id строки. Новый id и копия являются новой записью. Явные документы даже без ЦФО через prepareExplicitDocument у CreatePLDocumentAction (FinanceFacade::createPLDocument, postPayroll, postDealSale, postDealCost, закрытие Marketplace) и FinanceFacade::createDocumentFromCashTransaction из CreateDocumentFromTransactionAction. Отдельная сборка документа и сторно DecideRefundPlAction через CashTransactionToDocumentService, проект источника также проверяется. LoanScheduleToDocumentService проекта не задаёт.
Приёмка — сначала отказные тесты, затем функциональные и интеграционные проверки Cash и Finance, PHPStan и стиль. Проверить ограничение компании, отсутствие записи при отказе, неизменность старых строк, сохранность пар.

## Stage 2 HIGH-LOCAL. Автоправила и варианты форм

2.1. Создание, редактирование, проверка и подтверждение через CashAutoRulePage и SaveCashTransactionAutoRuleAction, общий CashTransactionAutoRuleTargetValidator. Назначение общего ЦФО у старых правил не назначает проект.
2.2. План пары CashAutoRuleApplicationPlanner для preview, check, ручного ApplyAutoRuleToTransactionAction, ApplyAutoRulesForTransactionHandler на импорте и пересчёта CashAutoRuleRunPlanner (safe и replace). Включая снимок пар PreviewCashAutoRuleRunAction и CashAutoRulePreviewBuilder. Применение CashTransactionAutoRuleService::applyPlan только по changes. Сохранить независимые результаты, отдать причину без запросов на каждое правило.
2.3. Варианты CashTransactionFormResponse, CashAutoRuleFormResponse, DocumentCard и CashTransactionIndexController::projectPairs. Удалить локальные определения групп в формах. Проверить API и обработчики автоправил, повторное применение, устаревшие снимки и системный проект. PHPStan, стиль и модульные наборы.

## Stage 3 MEDIUM. Интерфейс

3.1. Проверить общий picker, динамическое добавление детей, отсутствие автоподстановок. 3.2. Выравнивание ReferenceCell и интервал TagPill. Приёмка Chromium, Vitest, TypeScript, ESLint, сборка. Бюджет, фильтры и отчёты не ограничивать. Финал — полные проверки, независимое внутреннее и внешнее ревью, два запроса из docs/tasks/reference-picker-modules/{plan,handoff}.md только чтением.
