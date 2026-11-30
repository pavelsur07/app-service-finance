### Stage 1: план продаж хранится и записывается — DONE (30.11.2026)

**Risk:** HIGH-LOCAL (новый модуль, миграция) · **Stage base commit:** `76ae6c11d` ·
**Branch:** `feat/marketplace-sales-plan`

## 1. Какую задачу решаем

Хранить план продаж «листинг × день» (шт, сумма до СПП, себестоимость) и записывать его двумя способами,
которые нужны экрану Stage 2: заполнение месяца с раскладкой по дням и импорт xlsx по дням.

## 2. Что будет результатом работы

- Модуль `MarketplaceSalesPlan`: таблица `msp_plan_day`, раскладка месяца, запись под блокировкой
  компании, чтение и запись файла плана, импорт с предпросмотром и отпечатком.
- Регистрация модуля: `doctrine.yaml`, phpat-правило, раздел `ARCHITECTURE.md`.

## 3. Что считаем выполненной работой

- Тесты ниже написаны первыми и зелёные; `SchemaInSyncWithMigrationsTest` зелёный.
- PHPStan по `src/MarketplaceSalesPlan` и `tests/*/MarketplaceSalesPlan` — без ошибок; CS — чисто.
- Отличия от `plan.md` записаны в итог этапа.

## 4. Чек-лист приёмки

- [x] `MonthSpread`: сумма дней = количество месяца; 100 шт на 30 дней — только 3 и 4.
- [x] Заполнение месяца пишет строку на каждый день с ненулевым количеством; повтор не меняет число
      строк; заполнение нулём удаляет месяц листинга.
- [x] Листинг другой компании — отказ, ничего не записано.
- [x] Предпросмотр файла ничего не пишет; применение с верным отпечатком пишет; с устаревшим — отказ;
      повторный импорт того же файла — «изменений нет».
- [x] Файл: запись → чтение возвращает те же значения; SKU с ведущим нулём и текст на «=» не портятся.
- [x] Каждый SQL модуля ограничен `company_id`.

## 5. Итог

**Work items:** 1.1–1.6, 1.8 (1.7 перенесён — см. ниже).

### Что сделано
- `site/src/MarketplaceSalesPlan/`: `Domain/MonthSpread`, `Domain/SalesPlanCell`, `Entity/SalesPlanDay` (только схема),
  `Application/Service/SalesPlanWriter`, `Application/FillSalesPlanMonthAction`, `Application/ImportSalesPlanAction`,
  DTO, исключения, `Infrastructure/Query/SalesPlanQuery::cells()`, `Infrastructure/Xlsx/SalesPlanXlsxReader|Writer`.
- Миграция `Version20261130120000` (`msp_plan_day` + CHECK на значения и маркетплейс), `doctrine.yaml`,
  phpat-правило `test_marketplace_sales_plan_reads_only_facades`, раздел и `Changelog` 2.269 в `ARCHITECTURE.md`.

### Отличия от plan.md
- `SaveSalesPlanAction` и `SalesPlanSaveResult` не созданы: в MVP нет ни одного вызывающего (на экране план
  пишут заполнение месяца и файл). Общая запись — `SalesPlanWriter`, обе точки входа держат транзакцию сами.
- Ошибки записи — исключение `InvalidSalesPlanException` в транзакции соединения DBAL (EntityManager не
  участвует, закрываться нечему); ошибки строк файла — список в итоге импорта.
- Листинг для записи — любой листинг компании на Ozon/WB, не только активный: иначе нельзя удалить план
  листинга, ушедшего в архив.
- Количество и рубли в файле — числовые ячейки, тексты — текстовые (в плане было «всё текстом»): так их
  можно считать в таблице; тест «запись → чтение» проходит.
- `SalesPlanQuery::byStep()` (1.7) переносится в Stage 5, где у него появляется вызывающий.
- Тест двух одновременных записей не написан: DAMA держит тест в одной транзакции, вторая сессия из теста
  невозможна. Порядок «блокировка → чтение → запись» проверен ревью.

### Проверки
- `phpunit tests/Unit/MarketplaceSalesPlan tests/Integration/MarketplaceSalesPlan` — 33 теста, OK (после внешнего ревью — 47).
- `SchemaInSyncWithMigrationsTest` — OK.
- PHPStan (`src/MarketplaceSalesPlan`, тесты модуля, `tests/Architecture`) — No errors.
- php-cs-fixer (`.php-cs-fixer.php`, без кеша) по файлам этапа — чисто.

### Внутреннее ревью
- Итераций 1. Найдено: MINOR — отрицательный чек из формы давал `InvalidArgumentException` вместо
  сообщения пользователю; исправлено, тест `testNegativeCheckIsUserError`.
- Лимит параметров PostgreSQL: upsert 500 × 9, удаление 500 × 2, чтение порциями по 1000.

### Внешнее ревью
- Требуется (HIGH-LOCAL, дифф > 500 строк). Codex, 1 раунд (`site/bin/external-review.sh 76ae6c11d --effort medium`).
- BLOCKER нет. IMPORTANT 4 — все подтверждены и исправлены, MINOR 2 — исправлены; итог: fixed without re-run.
  - Отпечаток импорта не видел правку ячейки после предпросмотра (3 → 5, затем другой пользователь 4) —
    в изменение и отпечаток добавлены прежние значения (`old*`); тест `testEditOfChangedCellAfterPreviewIsOutdated`.
  - Цена сверх 100 млн ₽ срывала весь импорт `InvalidArgumentException` — разбор вынесен в
    `Domain/RubleAmount` с пределом, это ошибка строки; тесты `RubleAmountTest`, `testPriceOverLimitIsRowErrorNotImportFailure`.
  - Текущие ячейки читались за весь интервал дат файла — теперь по точным парам (`SalesPlanQuery::cellsByKeys`).
  - Дробь из Excel (0,0000004) округлялась до «0» — удаление дня; теперь 14 значащих цифр, дробь не проходит
    проверку; тест `testFractionsAreNotRoundedAwayAndRowNumbersMatchExcel`.
  - MINOR: номер строки после пустой строки не совпадал с Excel (`SHOULD_PRESERVE_EMPTY_ROWS`); тест оставлял
    пустые временные файлы.
- Регрессионные тесты красные на коде до исправлений (3 из 3) и зелёные после. Модуль: 47 тестов, OK;
  PHPStan и CS по модулю — чисто.
