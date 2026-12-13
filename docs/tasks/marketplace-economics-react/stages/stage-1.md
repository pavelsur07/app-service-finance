### Stage 1: JSON API отчёта и сортировка по любой колонке — DONE

**Risk:** HIGH-LOCAL (новый эндпоинт)
**Stage base commit:** `23b8c5035`
**Work items:** 1.1, 1.2, 1.3 (порядок выполнения: 1.2 → 1.1 → 1.3 — красный тест сортировки написан на API)

#### What was done
- `GET /api/marketplace-economics/sku` — отчёт R1 в JSON: строки страницы либо группы, «Нераспределено»,
  «Итого», кабинеты, каналы, дни витрины, пагинация. Показатели — готовые значения `SkuMetrics`.
- `GET /api/marketplace-economics/sku/export` — xlsx по тем же параметрам; оба читают `SkuEconomicsRequest`.
- Сортировка по id любой колонки: затраты — по величине расхода, пустые значения в конце, текст без
  учёта регистра, ABC — класс A первым; группы — по той же колонке или по названию.
- Ошибки ввода — 422 `{error: {code, message, fields?}}`.
- HTML-страница не менялась, кроме того что принимает новые значения `sort`.

#### Files changed
- `site/src/MarketplaceEconomics/Api/Request/SkuEconomicsRequest.php` — new
- `site/src/MarketplaceEconomics/Api/Response/SkuEconomics{,Row,Group,Metrics}Response.php` — new
- `site/src/MarketplaceEconomics/Controller/Api/SkuEconomics{Report,Export}Controller.php` — new
- `site/src/MarketplaceEconomics/Infrastructure/Http/MarketplaceEconomicsExceptionListener.php` — new
- `site/src/MarketplaceEconomics/Application/DTO/SkuEconomicsFilter.php` — modified (`SORTS`, `LISTING_SORTS`)
- `site/src/MarketplaceEconomics/Application/Service/SkuEconomicsReportBuilder.php` — modified (сортировка)
- `site/config/packages/nelmio_api_doc.yaml` — modified (тег)
- `site/assets/api/schema.d.ts` — regenerated
- `site/tests/Functional/MarketplaceEconomics/SkuEconomics{Page,ByCategory}Test.php` — modified
- `ARCHITECTURE.md` — modified

#### Definition of Done
- [x] API отчёта и экспорта, один Request DTO
- [x] сортировка по любой колонке, прежние значения работают как раньше
- [x] 422 с кодом и полями
- [x] тесты: числа API на фикстурах HTML-тестов, сортировка, группы, изоляция компаний, 422, xlsx
- [x] `ARCHITECTURE.md`, OpenAPI, `schema.d.ts`
- [x] HTML-страница и фронт не менялись

#### Checks
- baseline: `php bin/phpunit tests/Functional/MarketplaceEconomics` — OK, 25 тестов, 355 проверок
- красный тест: `testSortsByAnyColumnCostsByExpenseAndEmptyValuesLast` — 422 на `sort=commission` до правки
- module: `php bin/phpunit tests/Functional/MarketplaceEconomics tests/Unit/MarketplaceEconomics` — OK, 47 тестов, 553 проверки
- PHPStan `src/MarketplaceEconomics tests/Functional/MarketplaceEconomics` — No errors
- php-cs-fixer (`.php-cs-fixer.php`, без кеша) по тем же каталогам — 0 файлов
- `nelmio:apidoc:dump` → `openapi-typescript` — `schema.d.ts` +339 строк, удалений нет

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none
- MINOR fixed: пустые значения `tags[]=` / `category[]=` уходили в запрос как id — отфильтрованы, проверка в тесте;
  имена OpenAPI-схем приведены к именам классов (иначе Nelmio падает на «Multiple definitions»)
- FOLLOW-UP: нет

#### External review
- required: no (раунд на handoff)

#### Risks / reviewer focus
- слушатель ошибок стоит с приоритетом 513 — раньше слушателя `babdev/pagerfanta-bundle` (512), который
  превращает страницу вне диапазона в 404
- затраты сортируются по величине расхода: при «по убыванию» на экране числа идут от −300 к −50

#### Next
- continue to Stage 2 automatically
