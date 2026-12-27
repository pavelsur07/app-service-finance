### Stage 1: JSON API обеих вкладок — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `fcb857d9e`
**Work items:** 1.1, 1.2, 1.3

#### What was done
- 11 маршрутов `/api/marketplace-sales-plan/*`; логика «Сохранить дни» перенесена из контроллера в `SaveSalesPlanDaysAction`.
- Одновременная правка и устаревший предпросмотр — 409 `plan_changed` (на Twig-экране это был текст ошибки).

#### Checks
- baseline: 107 тестов модуля — зелёные
- targeted: Unit, Integration, Functional модуля и `ModuleAccessTest` — 141 тест, 688 проверок, зелёные
- PHPStan по модулю — 0 ошибок, baseline не менялся; CS — чисто; типы пересобраны, прежние строки `schema.d.ts` целы
- тесты написаны вместе с кодом, отдельного красного прогона не было

#### Internal review
- формат ответов, область компании, CSRF до проверки права, порядок «предпросмотр → сверка → применение» — замечаний нет

#### Next
- continue to Stage 2 automatically
