# self-buyouts: самовыкупы в экономике SKU

Baseline: `phpunit tests/Unit/MarketplaceEconomics tests/Integration/MarketplaceEconomics tests/Functional/MarketplaceEconomics`
— OK (62 tests, 579 assertions), pre-existing failures нет.

## Правило расчёта

Отметка `(company, listing, date) → N шт., вознаграждение агента, товар вернулся`. Для SKU × день
`S` — проданные штуки (`sale`), `n = min(N, S)`; доля `n / S` строк канона SKU видов `sale`,
`commission*`, `logistics_to*`, `acquiring` переносится парой: минус в своей статье, плюс в
`self_buyout` (СМ2); `spp`/`coinvestment` — минус долей (справочно). Вне канона (уровень
`external`, в тождество не входит): оплата за товар = −(доля продажи − доля СПП и соинвестирования),
вознаграждение × n / N, себестоимость не вернувшегося товара. Себестоимость n штук сторнируется строкой
`cost_price` с ключом `self_buyout`, `me_day.cost_price_minor` и фасад не меняются (ОПиУ как прежде).
Несопоставленные штуки (N > S) — видны в списке отметок. Все строки — ключ `self_buyout`.

## Stage 1: данные и расчёт витрины
Risk: HIGH-LOCAL (миграция, финансовая формула)
stage_base_commit: 01360a83c
Definition of Done:
- таблица `me_self_buyout`, unique `(company_id, listing_id, buyout_date)`; Action сохранить (пакет,
  upsert) / удалить; день витрины помечается к пересчёту в той же транзакции под блокировкой дня витрины
- калькулятор строит пары самовыкупа; Σ витрины = Σ канона; `costPrice()` не меняется
- уровень `external` исключён из гейтов и `daySums()`; `alloc=0` сохраняет строки самовыкупа
- `SkuMetrics`: `selfBuyout`, `selfBuyoutQty`; НДС самовыкупа — в `selfBuyout`
- `RULES_VERSION` → `economics-8`
- тесты: калькулятор (ветки), Action (happy, чужой листинг, повтор), интеграция пересчёта, НДС
- ARCHITECTURE.md + changelog
- исключено: API, отчётные колонки, экран
Work items:
- 1.1 — миграция, entity-схема, `SelfBuyoutStore`
- 1.2 — калькулятор + `RefreshEconomicsDayAction`
- 1.3 — `SaveSelfBuyoutsAction` / `DeleteSelfBuyoutAction` + инвалидация дня
- 1.4 — `SkuMetrics`, `SkuEconomicsQuery` (НДС), гейты
Stage checks:
- module tests, phpstan по модулю, cs по изменённым
Reviewer focus:
- тождество канона, знаки, округление, порядок блокировок, IDOR

## Stage 2: API отметок и отчёты
Risk: MEDIUM
Definition of Done:
- API: список отметок за период со статусом «учтено n из N», сохранить, удалить, импорт xlsx/CSV с
  предпросмотром ошибок (артикул продавца / SKU МП)
- R1/R2/xlsx: `self_buyouts=1|0` (по умолчанию 1), колонки «Самовыкупы, шт», «Самовыкупы, ₽»,
  «Стоимость самовыкупа», «Доля самовыкупов, %»
- R3: строка самовыкупов и SKU с долей > 20 %
- тесты functional API + отчётов
Work items:
- 2.1 — API отметок + импорт
- 2.2 — фильтр и колонки R1/R2/xlsx
- 2.3 — R3

## Stage 3: экран отметок и колонки (frontend)
Risk: MEDIUM
Definition of Done:
- вкладка «Самовыкупы»: таблица, добавление/правка/удаление, импорт файла с предпросмотром
- переключатель вида и колонки в R1
- loading / empty / error состояния
