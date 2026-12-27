### Stage 1: сводка импорта и очередь — DONE

**Risk:** HIGH-LOCAL · **Stage base commit:** `add4dc5da`

#### Сделано
- Операция хранит создавшую её загрузку: файл, 1С, банк. Повторная загрузка происхождение не меняет.
- Журнал импорта делит строки источника на создано, сопоставлено, дубль, ошибка, пропущено.
- `GET /api/cash/assignment-queue`: сводка по статусам, группы, строки, предложения правил и ИИ вместе.

#### Проверки
- Красный тест до кода: `ImportBankStatementDayTest` — нет колонки `import_log_id`, чужой журнал принимался.
- `tests/Functional/Cash/Api`, `tests/Unit/Cash`, `SchemaInSyncWithMigrationsTest` — 694 OK.
- `tests/Integration/Cash`, `tests/Functional/Cash/Controller` — 1093 OK.
- `tests/Integration/BankSync`, `OneC`, `Cash/Application` — 408 OK (до правок стиля).
- PHPStan по изменённым файлам — 0 ошибок; php-cs-fixer — применён.

#### Внутреннее ревью
- BLOCKER/IMPORTANT: нет. Исправлено MINOR: выравнивание чужих docblock-ов убрано из диффа.
- FOLLOW-UP: у синхронизации банка и пакетов 1С нет номера исходной строки; понадобится в C1.
