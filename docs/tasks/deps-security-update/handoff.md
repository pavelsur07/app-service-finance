# Handoff: Stage 1, PHP-пакеты

PR #3413, база `master` `329dcdb8b`. Миграций нет, код приложения не менялся.
Проверки и ревью — `stages/stage-1.md`. Stage 2 и 3 — отдельные PR, не начаты.

## После деплоя
- вход, сохранение сессии, частота 429 на входе;
- health, глубина очередей, failed-транспорт;
- импорт и экспорт XLSX;
- IP клиента за Traefik;
- новые ошибки в Sentry.

## Откат
Revert PR. Сообщения, поставленные новой версией, старая читает.

## FOLLOW-UP
- Нестабильный тест `testDescriptionJobDefersWhileAnotherConnectionOwnsAccountLock`.
- `make site-stan` одним процессом не уложился в 2 ГБ на холодном кеше.
- DBAL 4.6 вместе с ORM 3.8 и DoctrineBundle 3.4.
