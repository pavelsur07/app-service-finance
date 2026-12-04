# Новый формат продажи Ozon by-day с 01.12.2026

## 1. Задача

С 01.12.2026 Ozon изменил поля `posting.products[].commission` в
`/v1/finance/accrual/by-day` у всех кабинетов (проверено на проде 04.12 у
кабинетов 3f4d87cc и b57d7682, все схемы FBO/FBS/Select):

| Поле | до 30.11 | с 01.12 |
|---|---|---|
| `sale_amount` | `seller_price × qty` = `sale_price + bonus + coinvestment` (17 031 из 17 032 строк ноября) | `sale_price + coinvestment` (1273 из 1273 строк декабря) |
| `bonus` | СПП, внутри `sale_amount` | доплата Ozon сверх `sale_amount`, чаще 0 |
| `commission` | ~52 % от цены до СПП (в ней же зачёт СПП) | 1–6 % / фикс |
| `total_amount` | `sale_amount + commission + услуги` | `sale_amount + bonus + commission + услуги` |

Мы считали выручку до СПП из `sale_amount`: с 01.12 она = цена после СПП
(выручка у b57d7682: 427 тыс. → 181 тыс. ₽/день), СПП ≈ 0, `bonus` уходит в
карантин `ozon:unexplained` (b57d7682: 12–16 тыс. ₽/день). То же в легаси
(ОПиУ из `marketplace_sales`): выручка занижена, `bonus` теряется.

## 2. Результат

Раскладка нового формата приведена к ноябрьской, чтобы месяцы были сравнимы:

- выручка до СПП = `seller_price × qty`;
- СПП (справочно) = `seller_price × qty − sale_amount`; выручка с СПП =
  выручка − СПП − соинвестирование = `sale_price`, как в ноябре;
- зачёт СПП (`sale_amount + bonus − seller_price × qty`, обычно < 0) — в
  комиссию, где Ozon держал его до 01.12; `bonus` в нём же, отдельным кодом для
  сверки с кабинетом;
- сумма компонентов = `total_amount`, карантина `ozon:unexplained` нет.

Признак нового формата — по строке, не по дате: ключ `sale_commission` есть и
равен `null` (прод: 0 из 42 195 строк октября–ноября, 1273 из 1273 декабря).
Тождества сумм формат не различают: ноябрьская строка 233/193 без `bonus`
выглядит как декабрьская.

## 3. Что выполнено

- [x] Переводчик `AccrualByDayTranslator`: правила `ozon-by-day-4`,
  компоненты `ozon:calc:spp` (СПП), `ozon:calc:spp_offset` и
  `ozon:field:bonus:payout` (комиссия); тесты на обе формы.
- [x] Легаси: выручка/возврат по `seller_price × qty` (продажи, возвраты),
  строка комиссии «Зачёт СПП Ozon» в затратах, та же база в сверке сырья
  `OzonRawAccrualTotalsQuery`; тесты.
- [x] После деплоя (04.12, #3192): переперевод дней ≥ 01.12 — сам (`RULES_VERSION` сменилась,
  cron `*/15`); легаси — `app:marketplace:ozon-financial-reports:sync
  --company-id=<id> --days-back=N` по кабинетам с декабрьскими днями (запускает
  Владелец); сверка с `measurements/before.txt` — сошлось.
- Замер «до» — `measurements/before.txt` (04.12).

## 4. Чек-лист приёмки

- [x] Unit: строка декабря (7000 / 3569,63 / bonus 0) → sale 7000, spp
  3430,37, coinvestment 35,34, Σ = total, без `ozon:unexplained`.
- [x] Unit: строка декабря с `bonus` ≠ 0 и возврат декабря → Σ = total.
- [x] Unit: ноябрьская строка раскладывается как раньше (фикстура без изменений).
- [x] Unit легаси: продажа/возврат декабря → выручка `seller_price × qty`;
  затраты содержат зачёт СПП; Σ выручки и комиссий = Σ (`sale_amount + bonus +
  commission`).
- [x] Гейты: PHPStan по каталогам модулей, CS, unit.
- [x] Прод после деплоя (04.12, `measurements/after.txt`): `moz_quarantine` без `ozon:unexplained` за 01.12+;
  выручка до СПП в каноне за 01–03.12 = Σ `seller_price × qty` (b57d7682:
  347 328 / 342 695 / 376 374 ₽ по продажам) — сошлось в каноне и легаси.
