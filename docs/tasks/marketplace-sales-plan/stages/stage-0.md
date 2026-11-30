### Stage 0: проверка данных на проде — DONE (30.11.2026)

**Risk:** LOW (только чтение) · **Branch:** `docs/marketplace-sales-plan` · **Код не менялся**

## 1. Какую задачу решаем

До плана этапов проверить на данных прода, из чего можно собрать факт «Заказано / Выкуплено» по дню
заказа и есть ли в заказах цена до СПП. Симптом без данных — не основание проектировать поток.

## 2. Что будет результатом работы

Ответы с цифрами на пять вопросов:

1. Есть ли цена до СПП в заказах Ozon и WB.
2. Где сейчас лежат заказы и с какой даты.
3. За сколько дней заказ доходит до выкупа или отмены (когда когорта «закрыта»).
4. Объёмы — для оценки нагрузки на канал фактов.
5. Что мешает: лимиты API, привязка к листингам, кабинеты.

## 3. Что считаем выполненной работой

Каждый вопрос закрыт запросом на чтение через `codex-psql-ro` или чтением кода `origin/master`
(`bb93c9a49`); в отчёт идут только агрегаты, без сырых записей, номеров отправлений и названий компаний.

## 4. Чек-лист приёмки

- [x] Цена до СПП Ozon — сверена с начислениями построчно.
- [x] Цена до СПП WB — сверена с отчётом о реализации по `srid`.
- [x] Срок до выкупа и отмены — перцентили по обоим маркетплейсам.
- [x] Покрытие сырья заказов Ozon по кабинетам и датам.
- [x] Потребители легаси-заказов `Ingestion` найдены (или подтверждено, что их нет).
- [x] Решения, которые меняются по фактам, перечислены в разделе 6.

## 5. Результаты

### 5.1. Где сейчас заказы

| Источник | Что есть | С какой даты | Вывод |
|---|---|---|---|
| `ozon-fetcher`, сырьё `ozon.orders.fbo` / `.fbs` | 4 кабинета, 44 дня, 176 из 176 задач `done`, сбоев 0 | 18.10.2026 | основа факта Ozon; **фактами в Symfony не публикуется** |
| Легаси `ingest_orders` Ozon | 46 987 заказов | 25.08–19.10.2026, остановлен 19.10 в 09:32 | годится только для сверки цены и сроков |
| Легаси `ingest_orders` WB | FBO 2 969, FBS 2 565 | с июля, грузится | не годится: листинг найден у 5,9 % (FBO) и 60 % (FBS), цены у FBO нет |
| Воронка `mfn_row` | Ozon 4 кабинета, WB 3 кабинета | 19.10.2026 | сверка количества; сумм до копейки не даёт |
| Факты `wb.finance.sales-report.daily` | 3 кабинета, 30 934 факта | 18.08.2026 | в строке есть `srid`, `orderDt`, `saleDt`, `retailPriceWithDisc` — **выкуп WB с привязкой к заказу уже есть** |
| `wb-fetcher`, заказы | ресурса нет | — | нужен `wb.orders` |

Потребителей `ingest_orders` вне модуля `Ingestion` в `site/src` и `site/templates` нет.

### 5.2. Цена до СПП

**Ozon — подтверждено.** Цена позиции отправления (`products[].price`) равна `seller_price` начисления:

| Проверка (10.09–15.10.2026) | Значение |
|---|---|
| Совпавших пар «отправление × SKU» | 26 420 |
| Цена заказа = `seller_price` | 26 420 (100 %) |
| Сумма по заказам / по начислениям | 34 939 655 ₽ / 34 939 655 ₽ |
| Цена после скидки Ozon (`sale_price`) на тех же парах | 19 454 970 ₽ (−44 %) |

При количестве больше 1 (0,3 % строк: 91 из 29 586 за октябрь) `seller_price` — цена за единицу:
`sale_amount = seller_price × quantity` во всех 91 строке.
Оговорка: сверка сделана на заказах старого метода (до 19.10). На новых `/v3/posting/fbo/list` и
`/v4/posting/fbs/list` то же равенство — пункт приёмки этапа 2.

**WB — в сохранённых данных цены до СПП нет.** Сверка легаси-заказов с отчётом о реализации по `srid`:

| Поле заказа | Совпало с ценой до СПП (`retailPriceWithDisc`) | Сумма против суммы до СПП |
|---|---|---|
| FBO, `finishedPrice` (statistics) | 10 из 1 133 | 1 899 031 ₽ против 3 011 901 ₽ |
| FBS, `price` (marketplace-api) | 0 из 1 118 | 3 359 182 ₽ против 4 672 572 ₽ |

Значит, для WB цена до СПП берётся только из `priceWithDisc` statistics-api (по документации WB;
легаси поле не сохранял — проверить негде). Равенство `priceWithDisc` заказа и `retailPriceWithDisc`
продажи по `srid` — пункт приёмки этапа 5.

**Воронка.** WB: средний выкуп в воронке 3 577 ₽ против 3 517 ₽ до СПП и 2 318 ₽ после СПП в отчёте о
реализации (когорта 01–20.11) — суммы воронки WB в базе «до СПП». Ozon: база суммы воронки не
доказана (общего полного дня с заказами нет). Воронка остаётся сверкой количества, не источником сумм.

### 5.3. Срок от заказа до исхода

| | p50 | p80 | p90 | p95 | p99 | Позже 30 дней |
|---|---|---|---|---|---|---|
| Ozon, заказ → начисление продажи (заказы сентября, 19 197 шт) | 3 | 6 | 9 | 11 | 17 | 0 |
| WB, заказ → продажа (1 846 продаж, заказы 01.08–19.10) | 6 | 10 | 14 | 16 | 25 | 6 (0,3 %) |
| WB, заказ → отмена, FBO (822) | 4 | — | 13 | — | 24 | макс. 41 |
| WB, заказ → отмена, FBS (717) | 7 | — | 18 | — | 36 | макс. 77 |

Исходы заказов Ozon за сентябрь (23 591): выкуплено 82,3 %, отменено 17,6 %, не дошли до исхода 0,09 %
(21 заказ; 5 из них выкуплены на 38-й день). У 98,9 % заказов со статусом «доставлено» есть
начисление продажи.
WB, когорта 01–20.11 по воронке: заказано 1 307, отменено 723 (55 %), выкуплено 501, в пути 83.

Вывод: когорта закрыта через 30 дней (совпадает с хвостом перечитывания заказов). Через 14 дней
известно больше 95 % выкупов Ozon и 90 % выкупов WB.

### 5.4. Объёмы и справочники

| Показатель | Ozon | WB |
|---|---|---|
| Заказов на кабинет в день, среднее / максимум | 224 / 1 465 | 17 / 78 |
| Листингов / SKU | 950 / 950 (1 листинг на SKU) | 553 / 398 (до 7 размеров на карточку; 198 листингов у 43 карточек с размерами) |
| Продаж без листинга в «Экономике SKU» за ноябрь | 0 % | 0 % |
| Подключений продавца | 4 (по одному на компанию) | 3 (по одному на компанию) |

- Unique `(company_id, marketplace, connection_type)`: «кабинет» сейчас равен «маркетплейс компании».
- `sf_fact`: около 335 тыс. строк, 547 МБ; старые версии записей не удаляются. Заказы добавят порядка
  25–30 тыс. отправлений Ozon в месяц, каждое меняет статус 3–5 раз.
- Лимит statistics-api WB — 1 запрос в минуту на продавца; тем же методом раз в час ходит легаси-cron
  `wildberries_orders_statistics`.
- Сегодняшний день заказов Ozon перечитывается каждый проход планировщика (раз в час), хвост 30 дней —
  раз в сутки; статус заказа старше 30 дней в сырье не обновляется.

## 6. Что изменилось в решениях

| Было в предложении | Стало | Почему |
|---|---|---|
| Для WB два новых ресурса: `wb.orders` и `wb.sales` | один: `wb.orders` | выкуп с `srid` уже есть в фактах отчёта о реализации |
| План: SKU × кабинет × день | листинг × день | кабинет один на маркетплейс, листинг принадлежит маркетплейсу |
| Факт заказов можно временно взять из `Ingestion` | нельзя | Ozon остановлен 19.10, у WB нет цены и листингов |
| Сумму заказов можно сверять с воронкой | только количество | база сумм воронки Ozon не доказана |
| Глубина факта не оговаривалась | Ozon — с 18.10.2026, WB — до 90 дней назад от запуска | глубина сырья и statistics-api |
| Возвраты после выкупа — колонка MVP | вне MVP | требуют отдельной привязки; доля 1,3 % (Ozon) и 7 % (WB) продаж октября |

## 7. Риски, которые остались

1. Цена до СПП в заказах WB (`priceWithDisc`) и в новых методах Ozon подтверждается только первыми
   фактами после запуска — это пункты приёмки этапов 2 и 5, без них этапы 3 и 6 не начинаются.
2. Рост `sf_fact`: заказы публикуются урезанной записью без меняющихся полей; размер за первую неделю
   замеряется на этапе 2.
3. Общий лимит statistics-api с легаси-cron: при запуске `wb.orders` легаси-строка cron снимается
   (потребителей нет) — решение Владельца, TASK.md §8.

## 8. Запросы для повторения замеров

Только чтение, через `codex-psql-ro`. На этапах 2 и 5 источник заказов в запросах 1 и 2 меняется с
легаси-таблиц на факты заказов в `sf_fact`.

**1. Цена заказа Ozon против `seller_price` начисления.**

```sql
WITH f AS (
  SELECT company_id, payload->>'unit_number' AS posting, p->>'sku' AS sku,
         (p->'commission'->'seller_price'->>'amount')::numeric AS seller_price
  FROM sf_fact, jsonb_array_elements(payload->'posting'->'products') p
  WHERE resource_type = 'ozon.finance.accrual-by-day'
    AND period_key BETWEEN '2026-09-10' AND '2026-10-15'
    AND payload->>'accrued_category' = 'POSTING'
    AND (p->'commission'->'seller_price'->>'amount')::numeric > 0
), o AS (
  SELECT io.company_id, io.external_id AS posting, it.external_sku AS sku,
         it.price_minor / 100.0 AS price
  FROM ingest_orders io JOIN ingest_order_items it ON it.order_id = io.id
  WHERE io.source = 'ozon'
)
SELECT count(*) AS matched,
       count(*) FILTER (WHERE o.price = f.seller_price) AS equal,
       round(sum(o.price)) AS sum_orders, round(sum(f.seller_price)) AS sum_accruals
FROM f JOIN o USING (company_id, posting, sku);
```

**2. Цена заказа WB против отчёта о реализации по `srid`.**

```sql
WITH s AS (
  SELECT DISTINCT ON (company_id, payload->>'srid')
         company_id, payload->>'srid' AS srid,
         (payload->>'retailPriceWithDisc')::numeric AS price_before_spp,
         (payload->>'retailAmount')::numeric AS price_after_spp
  FROM sf_fact
  WHERE resource_type = 'wb.finance.sales-report.daily'
    AND payload->>'docTypeName' = 'Продажа' AND (payload->>'quantity')::int > 0
  ORDER BY company_id, payload->>'srid', period_key
), o AS (
  SELECT io.company_id, io.scheme, io.external_id AS srid, it.price_minor / 100.0 AS price,
         (io.attributes->>'finished_price_minor')::numeric / 100.0 AS finished
  FROM ingest_orders io JOIN ingest_order_items it ON it.order_id = io.id
  WHERE io.source = 'wildberries'
)
SELECT o.scheme, count(*) AS matched,
       count(*) FILTER (WHERE o.price = s.price_before_spp) AS price_eq_before_spp,
       count(*) FILTER (WHERE o.finished = s.price_before_spp) AS finished_eq_before_spp,
       round(sum(s.price_before_spp)) AS sum_before_spp, round(sum(o.price)) AS sum_price,
       round(sum(o.finished)) AS sum_finished
FROM o JOIN s USING (company_id, srid) GROUP BY 1;
```

**3. Срок от заказа до продажи WB.**

```sql
WITH s AS (
  SELECT DISTINCT ON (company_id, payload->>'srid')
         left(payload->>'orderDt', 10)::date AS od, left(payload->>'saleDt', 10)::date AS sd
  FROM sf_fact
  WHERE resource_type = 'wb.finance.sales-report.daily'
    AND payload->>'docTypeName' = 'Продажа' AND (payload->>'quantity')::int > 0
    AND left(payload->>'orderDt', 10) >= '2026-08-01' AND left(payload->>'orderDt', 10) < '2026-10-20'
  ORDER BY company_id, payload->>'srid', period_key
)
SELECT count(*) AS sales,
       percentile_disc(0.5)  WITHIN GROUP (ORDER BY sd - od) AS p50,
       percentile_disc(0.9)  WITHIN GROUP (ORDER BY sd - od) AS p90,
       percentile_disc(0.99) WITHIN GROUP (ORDER BY sd - od) AS p99,
       count(*) FILTER (WHERE sd - od > 30) AS later_than_30
FROM s;
```
