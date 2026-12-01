# marketplace-sales-plan — handoff

## Чек-лист

- [x] этапы 1–5 закрыты по своим чек-листам (`stages/stage-1.md` … `stage-5.md`); проверки после деплоя — ниже
- [x] полные гейты site (PR main): `site-cs-check` 0 из 4793, `site-cs-strict-types` 0, `site-cs-twig` + `lint:twig` 445 — чисто;
      `site-stan` (весь проект) — 0; unit 5207 OK, functional 1697 OK, integration 3295 — одно падение
      (`DoctrineMappingTypesTest`: `OrderDay::$controlQty` на штатном `bigint`) исправлено, гейт маппинга, схемы и
      модуль перепроверены точечно
- [x] PR B: Go — `go test -race`, `go vet`, `golangci-lint`; Symfony — CS, strict-types, PHPStan 0, unit 5113,
      functional 1683 OK, integration — одно падение `SchemaInSyncWithMigrationsTest` от окружения (в общей тестовой БД
      таблицы этой ветки; в PR B Symfony-миграций нет)
- [x] `make test-release-pipeline test-deploy-workflow test-frontend-release test-frontend-auth-routing` — OK;
      репетиция с временной PostgreSQL не запускалась: ветка не меняет релизный конвейер (только `docker/cron/app.cron`)
- [x] финальное ревью в новой сессии: BLOCKER нет; 2 IMPORTANT и MINOR 3–8, 10 исправлены (`ee207ae8b`), 9 — см. «Отличия от ТЗ»
- [x] внешнее ревью (Codex) всего диффа: 4 IMPORTANT — 3 исправлены (`5a5d22378`, `6cafdaf6c`), 1 отклонён с
      обоснованием; fixed without re-run
- [x] `ARCHITECTURE.md` (MarketplaceSalesPlan, MarketplaceOrders, Changelog 2.269–2.272), `docs/workflow/health-gates.md`
- [ ] PR B (ozon-fetcher, Stage 3) и PR main — релиз с миграциями по ответу Владельца
- [ ] после деплоя — проверки ниже

## Итог

- **PR B** `feat/ozon-orders-facts`: `ozon-fetcher` публикует отправления Ozon FBO/FBS фактами (контракт
  `source-fact-envelope` v1.7.0); goose-миграция `00011` ставит уже загруженные дни (с 18.10) в outbox.
- **PR main** `feat/marketplace-sales-plan`:
  - `MarketplaceSalesPlan` — план «листинг × день» (`msp_plan_day`, `Version20261130120000`), заполнение месяца,
    файл плана xlsx с предпросмотром; вкладка «План»;
  - `MarketplaceOrders` — заказы Ozon и продажи WB по дню заказа из фактов (`mord_line`, `mord_day`,
    `Version20261130150000`), cron `app:marketplace-orders:translate` каждые 15 мин, гейт 09:44;
  - вкладка «РнП» — план-факт по дню заказа: «Динамика» день/неделя/месяц и «Товары», выгрузка xlsx;
  - меню «Маркетплейсы → План-Факт».
- Миграции обеих веток создают только новые таблицы; `down` — `DROP` этих таблиц / снятие неподтверждённых пачек outbox.
  Чужие данные не меняются.
- Порядок выпуска: сначала PR B (источник факта Ozon), затем PR main. Обратный порядок безопасен: без фактов Ozon
  строки с планом Ozon помечены «факт неполный» и не подсвечиваются.

## Отличия от ТЗ

- TASK §3.4: отклонение и % выполнения «по среднему чеку и по валовой прибыли». Сделано по `plan.md` Stage 5: у
  чека — план и факт, у валовой прибыли — план, факт и отклонение; % выполнения — по шт и по сумме. Добавить
  колонки — отдельной правкой, если нужны.
- Внешнее ревью №1 (итог «Товаров» и карточка «План к дате» читаются двумя запросами) — отклонено: расхождение
  возможно только при записи плана в миллисекунды между запросами, ничего не сохраняется, повтор страницы
  показывает согласованные числа.

## После деплоя (read-only)

- PR B: `sf_period` `ozon.orders.fbo/.fbs` у 4 кабинетов с 18.10, карантин пуст, `price × quantity` против
  `seller_price` начислений ≥ 99 %, `app:source-facts:health-check` зелёный.
- PR main: `app:marketplace-orders:translate` перевёл все дни, `app:marketplace-orders:health-check` — 0;
  факт РнП = сумма когорт; доля «Без листинга» по компаниям; время отчёта за месяц на ~950 листингах < 3 с;
  проверка экрана Владельцем.

Итог 30.11.2026 (read-only, `codex-psql-ro`):
- #3180, #3181 и #3182 на проде. Перевод заказов: Ozon FBO и FBS — по 176 дней (39 067 и 2 490 строк), WB — 312 дней
  (2 742 строки); `mord_day` против `mord_line` — расхождений контрольных сумм 0 из 664 дней, строк без дня 0.
- Статусы Ozon — все из словаря: delivered 31 552, cancelled 6 012, delivering / awaiting_deliver /
  awaiting_packaging → ordered 3 993.
- Продано без листинга по SKU — 0 % суммы у обоих каналов (4 компании Ozon, 3 WB).
- Не проверено: `app:marketplace-orders:health-check` нет в wrapper `codex-console` — первый прогон cron 01.12 09:44,
  его же инварианты сверены SQL выше; время отчёта и экран — Владельцем.

## Stage 6 (после релиза, запрос Владельца 30.11)

Шапки «РнП» и «План» как в «Экономике SKU», боковая панель дней строки «План», `POST …/plan/days` — без миграций,
план и чек-лист — `stages/stage-6.md`.

## Stage 7 (запрос Владельца 01.12)

«По месяцу-основе» в боковой панели «План» — только для одного товара, не списком: «Подставить» кладёт в поля
месяца факт месяца-основы и цену на 1-е число, пишет «Разложить по дням». Без миграций, план и чек-лист —
`stages/stage-7.md`.

## Открытые вопросы (follow-up)

- Отправление с днём МСК не своего дня фактов пропускается без счётчика (`OzonOrderTranslator`): проверить по
  `sf_fact`, нет ли «потерянных» отправлений на границе суток (фильтр FBS v4 — `created_at` или `in_process_at`).
- Отчёт за год: до 366 запросов цен (`ponytail:` в `SalesPlanFactBuilder`) — замерить, при необходимости цены
  диапазоном дат.
- Выбор листинга Ozon при нескольких на SKU — наименьший id, как канон; «сначала активный» требует `is_active`
  в ответе `MarketplaceFacade`.
- Вторая очередь (TASK): `wb.orders`, план заказов, прогноз, возвраты.
- «По месяцу-основе» списком (много товаров сразу) — Владелец 01.12: не делаем.
