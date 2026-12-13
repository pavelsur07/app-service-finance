## Current checkpoint

**Phase:** Stage 1 / Work item 1.1
**Status:** implementing
**Stage base commit:** 23b8c5035

### Completed
- Phase 0: план, baseline.

### Checks and baseline
- `php bin/phpunit tests/Functional/MarketplaceEconomics` — OK, 25 тестов, 355 проверок (до изменений).
- Тесты локально: php-cli в сети `app-service-finance_default`, БД `app_test_mer` на `asfr-pg`, Redis `asfr-redis`.

### Review status
- internal: не начато
- external: не начато

### Exact next action
- 1.1: красный тест сортировки по новой колонке → `SkuEconomicsFilter::SORTS` и сравнение в `SkuEconomicsReportBuilder`.

### Files to inspect first on resume
- `docs/tasks/marketplace-economics-react/plan.md`
- `site/src/MarketplaceEconomics/Application/Service/SkuEconomicsReportBuilder.php`
- `site/tests/Functional/MarketplaceEconomics/SkuEconomicsPageTest.php`
