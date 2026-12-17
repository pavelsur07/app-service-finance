# pl-report-react: отчёт ОПиУ `/finance/report/preview` на React

Задание Владельца (17.12.2026): «Рефакторинг отчета /finance/report/preview переводим отчет на React».
Вид, адреса, расчёт и выгрузки прежние; меняется только то, что фильтры работают без перезагрузки.

Baseline: `phpunit PlReportPreviewControllerTest PlReportFxDifferenceTest CompanyTaxProfileTest BudgetPagesTest` —
OK (71 tests, 841 assertions), падений до правок нет.

## Stage 1: общий разбор параметров и API
Risk: HIGH-LOCAL (новый эндпоинт, цифры отчёта)
stage_base_commit: fbc802ba0
Definition of Done:
- `GET /api/finance/pl-report` отдаёт тот же отчёт, что страница, JSON и XLSX; компания — только активная
- параметры адреса разбираются в одном месте, старые ссылки действуют
- расчёт (`PlReportCalculator`, `PlReportGridBuilder`, `PlReportProjectsCompareBuilder`) не меняется
Work items:
- 1.1 — `PlReportPreviewParamsResolver`, `PlReportPreviewBuilder`
- 1.2 — API и OpenAPI-схема
- 1.3 — контроллер страницы и выгрузок на общих классах

## Stage 2: React-остров
Risk: MEDIUM
Definition of Done:
- фильтры, группировка, режим — без перезагрузки; список и раскрытые статьи сохраняются; «Назад» работает
- цифры, подписи и ширины колонок совпадают с прежней страницей на одних данных
- состояния: загрузка, ошибка с «Повторить», пустой отчёт, смена компании в другой вкладке
Work items:
- 2.1 — остров `modules/finance/features/pl-report`, vitest, entry `pl_report_page`
- 2.2 — Twig-рамка, удаление партиалов `finance/report/preview/`
- 2.3 — сверка старой и новой страницы, документация

Stage checks: phpunit по Finance, PHPStan `src/Finance`, cs, twigcs, `npm run lint|build|test:unit`.
Reviewer focus: изоляция компании, семантика отбора (`null` / пустой список), совпадение экрана и выгрузок.

Вне задачи: отчёт ДДС, предпросмотр ОПиУ маркетплейсов, формулы, кнопка пересчёта регистра.

Оба Stage — один коммит: страница без острова не работает, отдельный коммит Stage 1 был бы нерабочим.
