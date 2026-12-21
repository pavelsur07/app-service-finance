### Stage 3: фронт — вкладка «Самовыкупы» и вид отчётов — DONE

**Risk:** MEDIUM
**Stage base commit:** `fbbc757e8`
**Work items:** 3.1, 3.2

#### What was done
- 3.1 Вкладка «Самовыкупы»: страница `/marketplace/economics/self-buyouts` (`SelfBuyoutsController`, шаблон, entry `marketplace_economics_self_buyouts_page`), остров `features/self-buyouts`: период в адресе, таблица со статусом «учтено n из N» / «нет продаж» / «пересчитывается», добавить и изменить (окно, поиск товара на сервере), удалить с подтверждением, загрузка xlsx с предпросмотром и записью исправных строк. Без права записи — только просмотр. Токен и адреса API перенесены из props R1 в props вкладки.
- 3.2 R1: переключатель «Как в отчёте МП» (`self_buyouts=0`), колонки «Самовыкупы» (шт., ₽, ₽/шт., доля %) только в управленческом виде, пояснение, вкладка. «Динамика» и вкладки ОПиУ / Качество данных — ссылка на вкладку; «Динамика» — тот же переключатель.
- Исправлено: в `schema.d.ts` Stage 2 попали строки `npm notice` из вывода контейнера (eslint падал на разборе) — убраны, `api:types:check` совпадает.

#### Files changed
- site/src/MarketplaceEconomics/Controller/{SelfBuyoutsController (new), SkuEconomicsController}
- site/templates/marketplace_economics/{self_buyouts (new), dynamics, _filters}.html.twig, marketplace_pl_projection/index, marketplace_quality/index
- site/assets/react/modules/marketplace-economics/features/self-buyouts/* — new; sku-economics/{state, columns, useSkuEconomics, SkuTable, SkuFilterBar, SkuEconomicsView, sku-economics.types} и тесты
- site/assets/react/entrypoints/marketplace_economics_self_buyouts_page.tsx — new; site/vite.config.js
- tests: SelfBuyoutApiTest (+1 страница и права), SkuEconomicsByCategoryTest, EconomicsDynamicsPageTest

#### Definition of Done
- [x] вкладка: таблица, добавить / изменить / удалить, импорт с предпросмотром; загрузка, пусто, ошибка, повтор
- [x] переключатель вида и колонки в R1, переключатель в «Динамике»
- [x] vitest на чистую логику (`selfBuyouts.test.ts`, state, columns)

#### Checks
- `npm run lint` — 0; `npm run test:unit` — 46 files, 391 tests OK; `npm run build` — OK; `api:types:check` (openapi-typescript diff) — совпадает; `tsc --noEmit -p .` (вне гейтов) — 0 ошибок
- phpunit `tests/{Unit,Integration,Functional}/MarketplaceEconomics` + MarketplaceQuality/PlProjection functional — OK (91 tests, 849 assertions; после правки теста «Динамики» — Functional/MarketplaceEconomics 33 OK)
- phpstan, php-cs-fixer (изменённые пути) — 0; lint:twig — OK
- ручной smoke в браузере — не выполнен: в окружении не запущен веб-сервер (только postgres и redis); разметка и props проверены функциональными тестами

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none. MINOR fixed: строки `npm notice` в `schema.d.ts`.
- FOLLOW-UP: смена даты или товара отметки — удалить и добавить заново.

#### External review
- required: no на Stage (MEDIUM); раунд — на handoff
