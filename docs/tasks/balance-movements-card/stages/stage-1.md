# Stage 1: API «Движений» и карточки

- `GET /api/balance/movements`, `GET /api/balance/{accounts,articles}/{id}/card`; `MovementsPageQuery`, `CardQuery`.
- `LedgerQuery::statement()` не изменён. Прежние `accountCard()`, `articleCard()`, `compare()` удаляются в Stage 2–3
  вместе со страницами, которые их вызывают.
- Сверка `before.json` с новыми запросами: ведомость, карточки построчно и «Сравнение» двух компаний — расхождений нет.
  Для ссылки «Сравнения» с одинаковыми датами сверяется остаток на конец: по таблице ТЗ начало не сдвигается, поэтому
  «На начало» — утро этого дня.
- Карточка на 10 000 движений (медиана 5 запусков): первая страница 104 мс, последняя 83 мс, поиск по второй стороне
  132 мс (первая версия — 2,1 с: построчный подзапрос заменён хешируемым), группа из 13 333 движений 97 мс.
- Тесты: новые `BalanceMovementsApiTest`, `BalanceCardApiTest`; на `CardQuery` перенесены проверки карточки из
  `LedgerReadAndPeriodTest` и `BalanceLedgerServiceTest`. PHPStan и CS чистые.
