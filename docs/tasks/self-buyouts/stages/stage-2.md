### Stage 2: API отметок и вид отчётов — DONE

**Risk:** MEDIUM
**Stage base commit:** `1d11fc0d0`
**Work items:** 2.1, 2.2, 2.3

#### What was done
- 2.1 API отметок: список периода с «учтено n из N» и `pending`, пакетная запись, удаление, поиск товара, предпросмотр xlsx (без записи). CSRF — `SelfBuyoutApiCsrfListener` (`X-CSRF-Token`, токен в props страницы R1). Ошибки — `MarketplaceEconomicsExceptionListener` (422/404/403).
- 2.2 `self_buyouts=1|0` в R1/R2/xlsx (`SkuEconomicsFilter::$selfBuyouts`, `SkuEconomicsQuery`), показатели `self_buyout_qty`, `self_buyout`, `self_buyout_per_unit`, `self_buyout_share` в ответе, сортировке и xlsx; `schema.d.ts` перегенерирован.
- 2.3 R3: строка самовыкупов недели и число SKU с долей > 20 % (`WeeklyEconomicsSummary::HIGH_SELF_BUYOUT_SHARE`).
- Отклонение от плана: CSV не поддержан — только xlsx (как импорт плана продаж); Excel сохраняет отметки в xlsx.
- Найдено тестом: дата-ячейка без формата приходит серийным числом Excel — разбирается (40000…60000).
- Архитектурный гейт (`testMarketplaceEconomicsReadsCanonOnly`) запрещает `Marketplace\DTO`: свой DTO `SelfBuyoutListing`.

#### Files changed
- site/src/MarketplaceEconomics/Controller/Api/SelfBuyout{List,Save,Delete,Listings,ImportPreview}Controller.php — new
- site/src/MarketplaceEconomics/Api/{Request/SelfBuyoutListRequest, Request/SaveSelfBuyoutsRequest, Response/SelfBuyout*Response} — new
- site/src/MarketplaceEconomics/Application/{DTO/SelfBuyout{Row,Listing,FileRow,PreviewRow}, Service/SelfBuyout{Listings,ImportParser}} — new
- site/src/MarketplaceEconomics/Infrastructure/{Xlsx/SelfBuyoutXlsxReader, Http/SelfBuyoutApiCsrfListener}, Exception/InvalidSelfBuyoutCsrfException — new
- SelfBuyoutStore (listQuery), MarketplaceEconomicsExceptionListener, SkuEconomicsController (props), SkuEconomicsRequest/Filter/Query, report builders, EconomicsDynamicsController, SkuMetrics, SkuEconomicsMetricsResponse, SkuEconomicsXlsxExporter, WeeklyEconomicsSummary, economics_weekly_report.txt.twig — modified
- site/assets/api/schema.d.ts — regenerated
- tests: Functional/SelfBuyoutApiTest (new, 3), SkuEconomicsPageTest (+1), SkuEconomicsByCategoryTest (xlsx, props), SkuMetricsTest, WeeklyEconomicsSummaryTest (+1)

#### Definition of Done
- [x] список / запись / удаление / поиск / импорт с предпросмотром; IDOR (чужая отметка — 404, чужой товар — 422), CSRF, право записи
- [x] переключатель вида и колонки в R1/R2/xlsx
- [x] R3: строка и порог 20 %
- [x] функциональные тесты, ARCHITECTURE.md, changelog 2.379

#### Checks
- module: `phpunit tests/{Unit,Integration,Functional}/MarketplaceEconomics tests/Integration/Company/Security tests/Architecture` — OK (83 tests, 779 assertions)
- phpstan (изменённые пути, phpstan.local.neon) — No errors; php-cs-fixer — 0 of 76; lint:twig — OK
- ModuleWriteGateCoverageTest — OK (новые POST/DELETE закрыты `MARKETPLACE_WRITE`)

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none. MINOR fixed: граница вознаграждения в API (≤ 99 999 999,99 ₽, иначе `Assert::range` в DTO дал бы 500), зависимость от `Marketplace\DTO`.
- FOLLOW-UP: смена даты или товара отметки — удалить и добавить заново (правка меняет штуки, вознаграждение, «вернулся»).

#### External review
- required: no (MEDIUM, без схемы и финансовых формул; раунд — на handoff)
