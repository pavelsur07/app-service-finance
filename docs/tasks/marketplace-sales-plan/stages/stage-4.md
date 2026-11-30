### Stage 4: модуль `MarketplaceOrders` — IN PROGRESS

**Risk:** HIGH-LOCAL (новый модуль, миграция, cron) · **Stage base commit:** `ef0ddc639` ·
**Branch:** `feat/marketplace-sales-plan`

## 1. Какую задачу решаем

Факт продаж по дню заказа: заказы Ozon (факты `ozon.orders.fbo/.fbs`, Stage 3) и продажи WB с днём заказа
(факты `wb.finance.sales-report.daily`) переводятся в одну таблицу строк, из которой собираются когорты
«канал × день заказа × SKU × размер».

## 2. Что будет результатом работы

- Таблицы `mord_line` (строка заказа Ozon / продажа WB) и `mord_day` (состояние перевода дня).
- `app:marketplace-orders:translate` (cron `11-59/15`) и гейт `app:marketplace-orders:health-check` (09:44).
- `MarketplaceOrdersFacadeInterface::cohortRows()` и `coverage()` — только чтение, только своя компания.

## 3. Что считаем выполненной работой

- Тесты по Work items 4.2–4.8 из `plan.md` зелёные; PHPStan по модулю и тестам — 0; phpat-правило модуля.
- `ARCHITECTURE.md`, `docs/workflow/health-gates.md`, `docker/cron/app.cron` обновлены.
- Внешнее ревью (HIGH-LOCAL) — green.

## 4. Чек-лист приёмки

- [ ] Ozon: строка на SKU отправления, день заказа — МСК, отправление чужого дня не переводится,
      повтор SKU складывается, товар без цены/SKU/количества — день не переводится и виден гейту.
- [ ] WB: «Продажа» с ненулевой выручкой → продажа, день заказа — `orderDt` (UTC) по МСК; остальное — нет.
- [ ] Перевод идемпотентен: повтор — ноль дней, новая ревизия заменяет день, сбой дня не мешает другим.
- [ ] Когорты: только своя компания; Ozon — заказано, продано, отменено, в пути; WB — продано, остальное `null`.
- [ ] Гейт: непереведённый день, расхождение контрольных сумм, статус вне словаря → exit 1.

Отличие от `plan.md`: одна таблица строк `mord_line` для Ozon и WB вместо `mord_line` + `mord_sale` —
одна замена дня и одна выборка когорт; у WB `order_ref` = `srid`, `line_key` = ключ факта отчёта.
Когортный SQL — в Facade, отдельного `OrderCohortQuery` нет.
