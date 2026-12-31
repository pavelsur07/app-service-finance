# Stage 1 и 3 — чтение: отчёт и список документов (HIGH-LOCAL)

- `GET /api/balance/report`: `ReportPageQuery` читает обе даты одним снимком через прежний `BalanceReportQuery`; `ReportCompareDate` — дата сравнения; черновики по дату; `SyncOverview` — только при `manage`.
- `GET /api/balance/documents`: `JournalQuery` — фильтры, `source`, счётчики вкладок, счета, оборот, связи; число запросов постоянно.
- Расчёт остатков, проведение и права не менялись. `LedgerQuery::journal()` удалён, `snapshot()` стал публичным.
- Тесты: `BalanceReportApiTest`, `BalanceJournalApiTest`, `ReportCompareDateTest`; прежние тесты журнала перенесены на `JournalQuery`. Страница за концом списка теперь последняя, а не ошибка — по TASK.
