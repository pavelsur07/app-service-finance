### Stage 3: заказы Ozon публикуются фактами — DONE (код), приёмка после деплоя

**Risk:** MEDIUM · **Ветка:** `feat/ozon-orders-facts` от `origin/master` (`bb93c9a49`), отдельный PR B ·
**Коммит:** `8e2bc015f`

## 1. Какую задачу решаем

Факт продаж Ozon по дню заказа берётся из отправлений. Сырьё `ozon.orders.fbo/.fbs` ozon-fetcher грузит с
18.10.2026, но фактами не публикует — Symfony его не видит.

## 2. Что будет результатом работы

ozon-fetcher отдаёт оба ресурса по контракту `source-fact-envelope` (v1.7.0), включая загруженные дни;
Symfony их принимает. Читателей в Symfony нет до Stage 4.

## 3. Что считаем выполненной работой

Тесты `splitOrders`, миграции, белого списка — зелёные; Go-гейты (`test -race` по пакетам, `vet`,
`golangci-lint`) и полные гейты Symfony — зелёные; после деплоя — приёмка ниже.

## 4. Чек-лист приёмки

- [x] Запись = отправление: `posting_number`, `status`, `created_at`, `products[]{sku, offer_id, quantity, price}`,
      типы как в источнике; товар без цены — `null`.
- [x] Перечитывание без смены статуса не меняет `payload`; смена статуса меняет; данных покупателя нет.
- [x] Форма страницы с `result` и без; пустой день — ноль записей; нет `postings` / номера — ошибка страницы.
- [x] Миграция 00011 ставит те же пачки, что `FinishTask`, повтор не дублирует.
- [x] Symfony принимает оба ресурса (`PullSourceFactsActionTest::testAcceptsOzonOrderFactsOfBothSchemes`).
- [ ] После деплоя: `sf_period` по обоим ресурсам у 4 кабинетов с 18.10, карантина нет.
- [ ] После деплоя: цена × количество = `seller_price` × количество начисления ≥ 99 % пар.
- [ ] После деплоя: прирост `sf_fact` за 7 дней записан; `app:source-facts:health-check` зелёный.

## 5. Итог

- `internal/facts/orders.go` — `splitOrders`, ключ `ozon:orders:{posting_number}` (номер `^[A-Za-z0-9_.-]{1,64}$`).
- `Resources` += оба ресурса → `FinishTask` ставит пачку каждой новой ревизии; миграция `00011` — история.
- Хранение в Symfony: `sf_fact` уникален по `(…, source_key, payload_hash)`; неизменная запись новой
  ревизии только сдвигает `last_seen_revision`, новая строка — только при смене статуса.
- Тесты, где `ozon.orders.fbo` служил примером непубликуемого ресурса (`facts_test`, `httpapi_test`,
  `ozonstore_test`), переведены на `ozon.returns`.
- Проверки: `go test -race` по 11 пакетам (с `TEST_DB_DSN` на PostgreSQL 15) — ok; `go vet` — ok;
  `golangci-lint` — 0 issues; Symfony `MarketplaceRawFacts` + `ServiceGateway` — 132 теста OK, PHPStan — 0.
