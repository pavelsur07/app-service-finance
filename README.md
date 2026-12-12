# App Service Finance

## Scheduler

* Scheduler работает только в проде (`docker-compose.prod.yml`), расписание — `docker/cron/app.cron`; в локальном compose сервиса нет.
* Ручной прогон любой команды локально (минуя cron): `docker compose run --rm site-php-cli php bin/console app:cash:auto-rules:enqueue -vvv`

## Управление пользователями

* Повысить пользователя до супер-админа: `docker compose exec -T site-php-cli php /app/bin/console app:user:promote-super-admin user@example.com`

### Смена пароля

* Залогиненный пользователь меняет пароль сам на странице `/profile/password`: нужно ввести текущий пароль, действует лимит 5 попыток / 15 минут на аккаунт (HTTP 429 при превышении), после смены регенерируется session id, все остальные сессии завершаются, на email приходит уведомление о смене.
* Аварийный сброс пароля из консоли (генерирует временный пароль): `docker compose exec -T site-php-cli php /app/bin/console app:user:reset-password user@example.com`

## Тесты

* Подготовка test-БД: `make site-test-prepare`
* Обычный интеграционный прогон: `make site-test-integration`
* Полная пересборка test-БД с фикстурами: `make site-test-db-rebuild`

`site-test-integration` не пересоздаёт БД и не загружает application fixtures при каждом запуске. Обычные integration/functional тесты изолируются транзакцией через DAMA Doctrine Test Bundle; PostgreSQL-specific сценарии с реальными commit/lock/schema checks должны наследоваться от `PostgresResetTestCase`.

## Обновление ключей шифрования

Секреты подключений (`api_key` маркетплейсов, токены МойСклад, учётные данные банков) хранятся в БД зашифрованными (sodium secretbox, версии ключей). Ключи задаются через GitHub Secrets: карта версий `APP_ENCRYPTION_KEYS_JSON` + активная версия `APP_ENCRYPTION_CURRENT_KEY_VERSION`.

* Ротация ключа (v1 → v2): строго по runbook'у `docs/maintenance/encryption-key-rotation.md` — секреты → деплой → `app:security:rotate-keys` (dry-run → `--execute` → контроль, все модули) → уборка старой версии.
* Никогда не удалять версию ключа из секрета, пока `app:security:rotate-keys` показывает записи на ней — данные станут нечитаемыми.
* Ключ — base64 от 32 байт: `openssl rand -base64 32`.

## Документация
- Правила и карта документов — `AGENTS.md`; контракты модулей — `ARCHITECTURE.md`; SPA — `apps/README.md`; сервисы — `services/README.md`; прод-доступ — `docs/maintenance/prod-access.md`.
