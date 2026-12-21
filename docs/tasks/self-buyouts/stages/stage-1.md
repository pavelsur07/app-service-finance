### Stage 1: данные и расчёт витрины — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `01360a83c`
**Work items:** 1.1, 1.2, 1.3, 1.4

#### What was done
- `me_self_buyout` (миграция Version20261221120000, сущность-схема `SelfBuyout`, `SelfBuyoutStore`).
- `DayEconomicsCalculator`: перенос доли SKU × день в `self_buyout` (СМ2), уровень `external`, сторно себестоимости; `RULES_VERSION` → `economics-8`.
- `SaveSelfBuyoutsAction` / `DeleteSelfBuyoutAction`, `EconomicsStore::lockDay` / `invalidateDays`; пересчёт берёт блокировку дня витрины до чтения отметок.
- `SkuMetrics::$selfBuyout` / `$selfBuyoutQty`, НДС самовыкупа в `SkuEconomicsQuery`; `alloc=0` сохраняет перенос.
- Гейты (`unbalancedDays`, `unallocatedTotals`) и `daySums()` исключают `external` и перенос самовыкупа из затрат.
- ARCHITECTURE.md (модуль MarketplaceEconomics), changelog 2.378.

#### Files changed
- site/migrations/Version20261221120000.php — new
- site/src/MarketplaceEconomics/{Entity/SelfBuyout, Domain/SelfBuyoutMark, Application/DTO/SelfBuyoutInput, Application/Action/{Save,Delete}SelfBuyout*, Infrastructure/Query/SelfBuyoutStore, Exception/*SelfBuyout*} — new
- site/src/MarketplaceEconomics/{Domain/DayEconomicsCalculator, Domain/EconomicsLevel, Domain/SkuMetrics, Infrastructure/Query/{EconomicsStore,SkuEconomicsQuery}, Facade/MarketplaceEconomicsFacade, Application/Action/RefreshEconomicsDayAction} — modified
- site/config/services_test.yaml — Actions public в тестовом контейнере
- tests: DayEconomicsCalculatorTest (+6), SkuMetricsTest (+1), Integration/SelfBuyoutsTest (new, 7)

#### Definition of Done
- [x] таблица, Actions, пометка дня в той же транзакции под блокировкой
- [x] Σ витрины = Σ канона; `costPrice()` и `daySums()` не меняются (интеграционный тест)
- [x] external вне гейтов; alloc=0 сохраняет перенос
- [x] SkuMetrics + НДС
- [x] тесты, ARCHITECTURE.md, changelog

#### Checks
- baseline: модульные тесты — 62 OK
- module: `phpunit tests/{Unit,Integration,Functional}/MarketplaceEconomics` — OK (76 tests, 711 assertions)
- related: ProjectionBuilder / Quality / Architecture — OK (20); SchemaInSyncWithMigrationsTest — OK
- phpstan (изменённые пути, phpstan.local.neon) — No errors; php-cs-fixer (.php-cs-fixer.php, strict-types) — 0

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none open; MINOR fixed: затраты гейта и `daySums()` без переноса самовыкупа (иначе выручка самовыкупа считалась затратой), тест конкурентного сохранения (55P03 под чужой блокировкой дня).
- FOLLOW-UP: разнесённые на SKU пулы без SKU (логистика, хранение) не переносятся в самовыкуп; день, впервые созданный пересчётом в момент правки отметки, догоняет ночной `--recent=45`; в управленческом виде «Затраты МП» (СМ3 − валовая) включают вознаграждение агента.

#### External review
- required: yes (HIGH-LOCAL, дифф src ~550 строк)
- rounds: 1 (Codex, `site/bin/external-review.sh 01360a83c --effort medium`); result: fixed without re-run
- confirmed fixed: IMPORTANT ×3 — встречный порядок блокировок Save/Delete (удаление теперь: дата → день витрины → строка; пакет сохранения сортируется), сторно штук при нулевой денежной доле, переполнение int в доле (BCMath + верхняя граница вознаграждения 100 млн ₽); тесты на каждое.
- reviewer limitations: только переданный дифф (sandbox Codex без чтения репозитория).
- ограничение теста: Delete проверен на ожидание блокировки дня (55P03); порядок «день → строка» однопоточным тестом не различим — подтверждён кодом.

#### Risks / reviewer focus
- `RULES_VERSION` economics-8: после деплоя cron пересчитает все дни витрины (существующий механизм).

#### Next
- continue to Stage 2 automatically
