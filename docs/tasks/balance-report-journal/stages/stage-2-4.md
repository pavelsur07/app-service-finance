# Stage 2 и 4 — интерфейс (MEDIUM)

- Острова `balance-report`, `balance-journal`; новые entry `balance_report_page`, `balance_journal_page`.
- Общее вынесено: `components/balance-totals.css` (из «Счетов»), `components/list-bar.css` (из «Сделок»), `isReversible` (общий с документом). Расширены `FilterPill` (icon), `ListPicker` (disabled), `PeriodFilter` (pillLabel; пустые даты больше не помечены ошибкой), `CategoryNameCell` (число вложенных можно скрыть).
- Удалены Twig-вёрстка обоих экранов, `_sync_report.html.twig`, `ui.tree`, стили `.balance-tree`. `.balance-kpis` остаётся: её использует карточка счёта.
- Проверено в браузере: 1920/1440/1280/1024/768/390 без горизонтальной прокрутки, клавиатура, «Назад», даты, карточка статьи, удаление черновика и отказ, сторно из списка, роль чтения.
