# deps-security-update: закрыть известные уязвимости зависимостей

Класс: Large (инфраструктура, Messenger, сессии, авторизация). Снимок — 2027-01-01,
`master` `329dcdb8b`.

Baseline: `composer audit --locked` — уязвимы 32 пакета, из них 23 `symfony/*`.
Тестовый baseline не снят: это первый Work item каждого Stage.

## Решения

- Остаёмся на Symfony 7.4 LTS (исправления ошибок до 11.2028, безопасность до 11.2029).
- Три поставки: у каждой своя ветка от свежего `master`, свой Draft PR и свой
  запрос «merge and deploy». Откат одной не тянет остальные.
- Порядок: PHP-пакеты → JS → образы. Миграции не планируются.
- Stage 3 меняет production Docker — отдельное согласие Владельца (`AGENTS.md` §3.3).

Вне scope: Symfony 8, PHPUnit 13, OpenSpout 5, psr7 3, Sentry 6, React 19, ESLint 10,
TypeScript 7; плановые миноры (DBAL 4.6, ORM 3.8, DoctrineBundle 3.4, PhpSpreadsheet 5.14,
Sentry 5.18, PHPStan 2.4, PHP CS Fixer) — отдельной задачей.

## Stage 1: PHP-пакеты без известных уязвимостей
Risk: HIGH-LOCAL
Ветка: `chore/deps-security-update`
stage_base_commit: `329dcdb8b`

| Пакет | Было | Цель |
|---|---|---|
| `symfony/*` (ветка 7.4) | до 7.4.23 | 7.4.28 (часть пакетов — 7.4.25/26) |
| `openspout/openspout` | 4.28.5 (жёсткий пин) | `^4.33.3` |
| `predis/predis` | 3.4.2 | 3.9.0 |
| `guzzlehttp/guzzle` / `psr7` | 7.16.1 / 2.13.2 | 7.19.2 / 2.13.9 |
| `egulias/email-validator` | 4.0.4 | 4.0.7 |
| `twig/twig`, `twig/extra-bundle` | 3.27.1, 3.24.0 | 3.32.1, 3.32.0 |
| `mtdowling/jmespath.php` | 2.9.1 | 2.11.0 |
| `symfony/ux-turbo`, `stimulus-bundle` | 2.36.0 | 2.36.5, 2.36.3 |
| dev: `phpseclib`, `masterminds/html5` | 3.0.58, 2.11.0 | 3.0.60, 2.15.1 |

Doctrine не трогаем. С флагом `-W` подтягивался DBAL 4.6, который объявляет
устаревшим `Type::getType()`, а ORM 3.7.5 вызывает его повсюду: гейт депрекейшенов
краснеет. Уязвимостей в Doctrine нет, поэтому DBAL 4.6 — в задаче плановых
миноров вместе с ORM и DoctrineBundle.

Definition of Done:
- `composer audit --locked` — 0 advisories (на копии lock-файла уже подтверждено);
- ни одного компонента Symfony 8.x в lock-файле;
- полные гейты зелёные, PHPStan baseline не вырос;
- пакеты `doctrine/*` в lock-файле не изменились;
- исключено: код приложения, кроме правок, без которых новые версии не работают.

Work items:
- 1.1 — baseline: `make site-stan`, `make site-test`, число тестов и падений.
- 1.2 — в `composer.json` заменить пин openspout на `^4.33.3`. Пин ставили ради
  PHP 8.2 (`925c23b81`), сейчас 8.4. Composer 2.11 с этим пином отказывается
  разрешать зависимости: версия уязвима.
- 1.3 — обновить в контейнере `site-php-cli`, с включённым Flex (без
  `--no-plugins`), иначе транзитивные пакеты уходят в Symfony 8:
  ```bash
  docker compose run --rm site-php-cli composer update \
    'symfony/*' 'twig/*' openspout/openspout guzzlehttp/guzzle \
    guzzlehttp/promises guzzlehttp/psr7 egulias/email-validator \
    mtdowling/jmespath.php predis/predis phpseclib/phpseclib masterminds/html5
  ```
  `bump-after-update` поднимет нижние границы в `composer.json`. Правки Flex в
  `config/` и `symfony.lock` разобрать поштучно.
- 1.4 — сверить lock с таблицей, прогнать `composer audit --locked`.
- 1.5 — проверить места риска, исправить поломки.

Где может сломаться:
- **Загрузка и выгрузка XLSX** (openspout, +5 миноров): импорт ДДС, начисления Ozon,
  сверка Marketplace, теги листингов, экспорты.
- **Redis** (predis 3.9): сессии, `HealthController`, `MessengerQueueSnapshotQuery`,
  `DocumentListState`, `AuthorizationStateClaims`.
- **Messenger**: сообщения, поставленные старой версией, должны читаться новой.
- **IP клиента**: `trusted_proxies: private_ranges`; исправления меняют разбор
  `X-Forwarded-*`, проверить rate limiter и аудит-логи.
- **MCP/OAuth**: PSR-7 мост в `UserMcpServer` и `McpOAuthServer`.

Stage checks:
- тесты Cash Import, Ingestion, Marketplace, BankSync, Mcp, Shared;
- handoff: `make site-stan`, `make site-cs-check`, `make site-cs-strict-types`,
  `make site-cs-twig`, `make site-test`; внешний review (`AGENTS.md` §7.2).

Reviewer focus:
- состав lock-файла, отсутствие Symfony 8, изменения от Flex, trusted headers.

После деплоя: вход и сохранение сессии, health, очереди и failed-транспорт без
роста, импорт и экспорт XLSX, новые ошибки в Sentry. Откат: revert PR.

## Stage 2: JS-инструменты сборки и тестов
Risk: MEDIUM
Ветка: `chore/js-tooling-security`
stage_base_commit: <записать перед первым Work item>

Definition of Done:
- `site`: `vite` ≥ 6.4.6 в пределах `^6`, `vitest` ≥ 4.1.12;
- `apps/account`, `apps/admin`: `vitest` ≥ 4.1.12, `typescript-eslint` новее 8.72.2;
- critical и high в `npm audit` закрыты; что закрыть нельзя — перечислено в PR с причиной;
- исключено: React 19 в `site`, Vite 7/8, ESLint 10, TypeScript 7.

Work items:
- 2.1 — baseline: typecheck, lint, unit, build в трёх проектах.
- 2.2 — `site`: поднять `vite` и `@typescript-eslint/parser`, обновить `yarn.lock`.
- 2.3 — `vitest` 3 → 4 в `site` (Vite 6 он поддерживает) и в обоих приложениях,
  правки конфигов и моков.
- 2.4 — транзитивные пакеты обновить в пределах диапазонов. `undici` и `cheerio`
  в `site` приходят через `@tabler/icons-webfont` → `svgtofont`; не пускают
  диапазоны — записать FOLLOW-UP.

Stage checks:
- `site`: `yarn typecheck`, `yarn lint`, `yarn test:unit`, `yarn build`;
- `apps/*`: команды из `apps/README.md`, Playwright в CI.

Reviewer focus:
- тесты не ослаблены ради vitest 4; состав бандла не изменился.

Откат: revert PR.

## Stage 3: базовые образы
Risk: HIGH-EXTERNAL — только после отдельного согласия Владельца
Ветка: `chore/base-images-update`
stage_base_commit: <записать перед первым Work item>

| Образ | Было | Цель | Где |
|---|---|---|---|
| PHP | 8.4.27 | 8.4.29 | 4 Dockerfile в `site/docker`, `config.platform.php`, комментарий в `phpstan.dist.neon` |
| nginx | 1.27 (без поддержки с 06.2025) | 1.30-alpine3.23 | `site/docker` dev и prod, `docker/frontend`, `landing`, `docker-compose.yml`, `docker-compose.frontend-auth.yml` |
| Alpine | 3.20 (без поддержки) | 3.24 | `services/ozon-fetcher`, `services/wb-fetcher` |

Definition of Done:
- все образы собираются, контейнеры проходят healthcheck;
- `nginx -t` зелёный на каждом конфиге;
- `composer validate` и `composer check-platform-reqs` зелёные на PHP 8.4.29;
- исключено: PHP 8.5/8.6, изменения Traefik, воркеров и `gateway/`.

Work items:
- 3.1 — PHP: Dockerfile, `config.platform.php`, хеш lock-файла.
- 3.2 — nginx: прочитать CHANGES 1.28–1.30 на ломающие изменения, обновить, `nginx -t`.
- 3.3 — Alpine в Go-сервисах: сборка, TLS-сертификаты, запуск.
- 3.4 — Composer: в dev-образе закреплён 2.8.5, production-сборка ставит последний.
  Закрепить одну версию, чтобы сборка была воспроизводимой.

Stage checks:
- сборка изменённых образов; `make site-test`; smoke локального стека; тесты Go-сервисов.

Reviewer focus:
- расширения PHP в новом образе, права пользователя, лимиты и таймауты nginx.

После деплоя: версии в контейнерах, health, 5xx, воркеры, fetcher'ы.
Откат: revert PR и повторный деплой.

## FOLLOW-UP
`composer audit` и `npm audit` по расписанию в CI и бот обновлений, чтобы
уязвимости не копились. В эту задачу не входит.
