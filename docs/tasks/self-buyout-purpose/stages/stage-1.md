### Stage 1: отметка с целью и расчёт — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `34aac33850aedc46dca8ececfcbec30947870fe0`
**Work items:** 1.1, 1.2, 1.3, 1.4

#### What was done
- `me_self_buyout.purpose`, CHECK, уникальность с целью; запись, журнал, импорт, шаблон, API.
- Цель строк витрины — в `allocation_key`; расходы на возврат товара — отдельная статья СМ2 вне продвижения, ДРР и CAC.
- R1, R2, xlsx, недельное письмо, Unit и его Excel.

#### Checks
- baseline: Unit MarketplaceEconomics + MarketplaceAnalytics — 192 теста, зелёные; новые тесты до кода — 6 ошибок
- module: Unit + Integration + Functional обоих модулей — 344 теста, зелёные
- миграция: вверх, вниз, вверх на тестовой БД; `SchemaInSyncWithMigrationsTest` — зелёный

#### Reviews
- internal и external — общие на задачу, см. `handoff.md`
