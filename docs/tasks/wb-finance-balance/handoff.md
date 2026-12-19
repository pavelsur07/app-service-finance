# Handoff — баланс WB

## Что сделано

- `wb-fetcher`: ресурс `wb.finance.balance` — `GET /api/v1/account/balance` раз в сутки с 21:00 МСК, `period_key` —
  день снимка; день сверяется после ожидания лимита, перед запросом (после полуночи — `snapshot_day_passed`);
  лимит метода 1/мин; публикуется фактом `wb:finance-balance`.
- Symfony: ресурс у WB-кабинетов и в фактах, строка карты покрытия «Баланс: снимок 21:00»; экран
  «Маркетплейсы → Баланс WB» (`/marketplace/wb/balance`, MarketplaceWb): баланс и «к выводу» по последнему снимку,
  история снимков за 30 дней. Без миграций.

## Проверки

- `make site-accept` — exit 0 (cs, strict types, PHPStan, Unit, Integration, Functional).
- `make wb-fetcher-test` / `-vet` / `-lint` — зелёные.

## Ревью

- Внутреннее (свежая сессия): BLOCKER 0, IMPORTANT 0, MINOR 5 — исправлены (проверка дня после ожидания лимита,
  тест повтора после полуночи, приоритет снимка, AGENTS.md сервиса, текст пустого экрана).
- Внешнее (Codex, 1 раунд): BLOCKER 0, IMPORTANT 2 (день проверялся до ожидания лимита; `null`/`NaN`/`Inf` в
  `current` проходили), MINOR 1 (текст пустого экрана) — исправлено, fixed without re-run.

## Приёмка после деплоя

1. После 21:00 МСК 19.12 — `sf_fact` `wb.finance.balance` у «Вумджой ООО» (19621cff, подключение b4c583ca…) и
   остальных WB-кабинетов; `service_coverage_row` без `failed`.
2. Форма ответа WB: `current`/`for_withdraw` числом или строкой, `currency` — метод живьём не проверялся.
3. Владелец сверяет баланс с «Финансы → Баланс» в кабинете WB.

## FOLLOW-UP

- Дат выплат WB не отдаёт; `sales-reports/list` (`forPaySum` по отчёту, без даты оплаты) — отдельной задачей.
- Запись в Баланс (`ACC_AR_WB`) — после начала первой книги, как у Ozon.
