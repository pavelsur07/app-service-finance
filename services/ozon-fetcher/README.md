# ozon-fetcher

Go-сервис: загрузка данных Ozon Seller API по всем активным кабинетам, raw в
S3, журнал загрузок в своей БД; выдача фактов Symfony по контракту
[source-fact-envelope](../_contracts/source-fact-envelope/v1/) (pull-модель,
после первой волны).

Зона ответственности (решение 21.10.2026): **все** ресурсы Seller API —
финансы, заказы, статусы отправлений, справочники; отдельных загрузчиков на
группы эндпоинтов нет. Лимиты Ozon — на кабинет, поэтому лимитер, очередь
кабинетов, `resource_stop` и выдача общие. Группы ресурсов различаются внутри:
свой тип периода (дни/месяцы у финансов, день с курсором и перечитыванием у
заказов), приоритет и лимит; очередь пока общая — одна задача кабинета
одновременно, порядок по приоритету (отдельные слоты — когда замер покажет вытеснение). Сейчас реализованы финансовые ресурсы первой
волны, баланс дня (`ozon.finance.balance` — долг Ozon и выплаты, [`docs/tasks/ozon-finance-balance/plan.md`](../../docs/tasks/ozon-finance-balance/plan.md)), отправления FBO/FBS (`ozon.orders.fbo`, `ozon.orders.fbs`, день МСК по дате
создания), начисления по ним (`ozon.finance.accrual-postings`, номера — из raw заказов; `docs/ozon-api.md`)
снимок каталога товаров дня (`ozon.products.list`, `ozon.products.info`), снимки остатков
(`ozon.stocks`, 05:00), цен (`ozon.prices`) и остатков по складам (`ozon.stocks.warehouses`), поисковая аналитика Premium
(`ozon.analytics.queries`, `ozon.analytics.queries.details`), воронка продаж по тарифу кабинета (`ozon.analytics.funnel`), возвраты (`ozon.returns`), снимки акций, поставок в пути и кластеров (`ozon.actions`, `ozon.supplies`,
`ozon.clusters`) — [`docs/tasks/ozon-orders-posting-list/stages/stage-1.md`](../../docs/tasks/ozon-orders-posting-list/stages/stage-1.md);
план загрузки Ozon — [`docs/tasks/marketplace-data-ingestion/plan-ozon.md`](../../docs/tasks/marketplace-data-ingestion/plan-ozon.md).
Реклама Ozon Performance — свой ключ, токен и слот очереди кабинета (`ozon.ads.*`,
[`docs/tasks/marketplace-data-ingestion/stages/ozon-6-ads-sync.md`](../../docs/tasks/marketplace-data-ingestion/stages/ozon-6-ads-sync.md)). Другие маркетплейсы — не здесь.

Статус: **загрузка raw** — кабинеты из Symfony, планировщик, диспетчер,
исполнитель, raw в S3, журнал в своей БД, `/internal/fetch-status`. Прод —
`docs/maintenance/ozon-fetcher-prod.md`. План работ по этапам —
[`docs/tasks/ozon-fetcher-ingestion/plan.md`](../../docs/tasks/ozon-fetcher-ingestion/plan.md);
ресурсы и лимиты Ozon — [`docs/ozon-api.md`](docs/ozon-api.md).

Код: очередь задач, исполнитель, диспетчер, цикл планировщика, лимитер,
снимок кабинетов, raw в S3, HTTP API и наблюдаемость — общее ядро
[`services/shared/fetchkit`](../shared/fetchkit/README.md) (с 02.11.2026). Здесь —
только Ozon: клиенты `internal/ozon`, `internal/ozonperf`, ресурсы и адаптер
исполнителя (`internal/executor`), план (`internal/planner`), лимиты
(`internal/limits`), миграции и слот рекламы (`internal/ozonstore`). Пакеты
`dispatcher`, `httpapi`, `connections`, `planner/scheduler.go` — тонкие обёртки
над ядром с прежним API.

Границы: сервис не пишет в БД Symfony, не решает об идемпотентности по
состоянию БД, не назначает категории ОПиУ, периоды и проводки
(`services/AGENTS.md` §1). Хранение — по `services/AGENTS.md` §9.

## Запуск (dev)

```bash
make ozon-fetcher-build     # сборка runtime-образа
make ozon-fetcher-up        # запуск сервиса (порт 8180)
make ozon-fetcher-migrate   # накат миграций на dev-БД
curl -s http://localhost:8180/health   # {"status":"ok"}
curl -s http://localhost:8180/ready    # {"status":"ready","db":"up"}
```

Dev-БД: контейнер `services-postgres` (compose-профиль `services`; init создаёт
БД `ozon_fetcher` и роль `svc_ozon_fetcher`, пароль dev-only). DSN прописан в
`services-ozon-fetcher-dev` как `DB_DSN`. Без `DB_DSN` сервис работает в
режиме без БД (`/ready` отвечает `db: disabled`).

## Схема БД

Только техническое состояние (`services/AGENTS.md` §9). Миграции —
`internal/ozonstore/migrations`, прогон — `make ozon-fetcher-migrate`.

| Таблица | Назначение |
|---|---|
| `fetch_task` | Что должно быть загружено: `(connection_ref, resource_type, period_key)`, статус (`pending → running → done \| not_ready \| failed_retryable \| failed_permanent`), приоритет, попытки, `next_run_at`, lease, курсор и номер следующей страницы, `content_hash` + `revision` |
| `fetch_attempt` | Журнал попыток (append-only): время, исход, HTTP-статус, страницы, байты |
| `raw_object` | Объект S3 на страницу попытки: `storage_uri`, sha256 несжатых байтов, размеры |
| `connection_state` | Кабинет: `last_served_at` (честная очередь), пауза после `auth` |
| `connection_limit` | Пара (кабинет, endpoint): ручное `rps_override`, адаптированная `rps_current` |
| `resource_stop` | Ресурс, снятый у Ozon (`obsolete_endpoint`), — не выдаётся никому |

`fetch_task.content_pages` (00004) — sha256 страниц текущей загруженной ревизии по порядку, 
`content_started_at` — запись её первой страницы: по ним зависимый ресурс (начисления по
отправлениям) читает страницы заказов из S3 и проверяет, что ревизия загружена после конца дня.
| `outbox_batch` | `00001`; очередь пачек фактов: указатель на ревизию дня, статус `new`/`acked`. Ставит `FinishTask` при новой ревизии публикуемого ресурса (`facts.Resources`); уже загруженные дни начислений поставила миграция `00008` |
| `sync_job`, `checkpoint` | `00001`, не используются |

Инварианты: у кабинета не больше одной `running`-задачи (частичный уникальный
индекс); страница и курсор пишутся одной транзакцией; просроченный lease
возвращает задачу в `pending` с сохранённым курсором.

Интеграционные тесты `shared/fetchkit/store` и `internal/ozonstore`
(а также `dispatcher`, `executor`): `TEST_DB_DSN` — пустая БД; без
переменной тесты пропускаются.

**Raw в S3** (`shared/fetchkit/rawstore`): ключ
`ozon/{connection_ref}/{resource_type}/{period_key}/{fetched_at}_{attempt}_p{NNN}_{sha8}.{ext}.gz`,
gzip исходных байтов, `If-None-Match: *`, sha256 несжатых — в метаданных и
`raw_object`. Интеграционный тест — `TEST_S3_ENDPOINT`, `TEST_S3_BUCKET`.

## Переменные окружения

Секреты — только env, значения не коммитятся (шаблон — `.env.example`).
Ключи Ozon в env не задаются: они приходят по кабинету из Symfony
(`marketplace-connections` v1) и живут только в памяти.

| Переменная | Назначение | Обязательная |
|---|---|---|
| `LISTEN_ADDR` | Адрес HTTP, по умолчанию `:8080` | нет |
| `DB_DSN` | PostgreSQL сервисной БД (на проде — общий инстанс в той же docker-сети, `sslmode=disable`, как у Symfony) | нет |
| `S3_ENDPOINT` | `https://s3.twcstorage.ru` | этап 8 |
| `S3_REGION` | `ru-1` | этап 8 |
| `S3_BUCKET` | `vashfindir-services-raw` | этап 8 |
| `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY` | Пара доп. пользователя бакета | этап 8 |
| `SYMFONY_INTERNAL_BASE_URL` | Базовый URL внутреннего API Symfony (`/internal/marketplace-connections`) | этап 6 |
| `INTERNAL_AUTH_TOKEN` | Токен направления «сервис → Symfony» (`/internal/marketplace-connections`) | этап 6 |
| `SERVICE_API_TOKEN` | Токен направления «Symfony → сервис» для `/internal/*` сервиса, ≥ 32 символов (`docs/architecture/service-gateway.md` §2.9); пусто — `/internal/*` закрыт (401). На проде — секрет `OZON_FETCHER_API_TOKEN` | нет |
| `CONNECTIONS_POLL_INTERVAL` | Интервал поллинга конфигурации, по умолчанию `5m` | этап 6 |
| `MAX_PARALLEL_CONNECTIONS` | Сколько кабинетов загружается одновременно (по умолчанию 4, на проде 2) | этап 10 |
| `SENTRY_DSN`, `SENTRY_RELEASE`, `SENTRY_ENVIRONMENT` | GlitchTip (на проде — свой проект, секрет `OZON_FETCHER_SENTRY_DSN`): записи ERROR уходят событием (теги `service`, `stage`, `error_class`, `connection_ref`, `resource_type`); пустой DSN — только лог | нет |
| `CONNECTION_ALLOWLIST` | Только эти кабинеты: `connection_ref` или `company_id` через запятую; пусто — все | этап 14 |
| `OZON_BASE_URL` | Seller API, по умолчанию `https://api-seller.ozon.ru` (на стенде — мок) | этап 11 |
| `OZON_PERFORMANCE_BASE_URL` | Performance API (реклама), по умолчанию `https://api-performance.ozon.ru` | этап 6 Ozon |
| `TAIL_DAYS`, `RECONCILE_WEEKDAY`, `FINAL_DAY`, `PLAN_EVERY` | Окна планировщика: 3, 1 (пн), 10, 1h | этап 11 |
| `ACCRUAL_POSTINGS_DAYS` | Начисления по отправлениям: сколько дней перед сегодня перечитывать (45, 1…90) | этап 3 Ozon |
| `ACCRUAL_POSTINGS_DAILY_DAYS` | Из них перечитываются каждые сутки (14, 1…90); старшие — раз в неделю | этап 3 Ozon |
| `ORDERS_FROM`, `ORDERS_TAIL_DAYS` | Отправления: первый день загрузки (YYYY-MM-DD МСК, по умолчанию `2026-10-18`, не глубже M-2) и сколько дней перед сегодня перечитывать раз в сутки ради смен статусов (30, 1…60); сегодня — каждый проход | заказы, шаг 1.3 |

## Внутренний API сервиса (контракты, к кодовым Stage'ам)

Сервис автономен (расписание + журнал загрузок); Symfony забирает готовое. Семантика
— `services/AGENTS.md` §3, контракты — `services/_contracts/`.

| Метод | Назначение |
|---|---|
| `GET /internal/source-facts?resource_type=…&after=…&limit=…` | Неподтверждённые пачки фактов ресурса (метаданные), контракт `services/_contracts/source-fact-envelope/v1`. Пачка — загруженная ревизия периода кабинета. Белый список — `facts.Resources` (сейчас `ozon.finance.accrual-by-day`, `ozon.finance.accrual-types`, `ozon.ads.statistics`, `ozon.analytics.funnel`, `ozon.orders.fbo`, `ozon.orders.fbs`), вне него — 422 |
| `GET /internal/source-facts/page?batch_id=…&page=N` | Записи страницы пачки: начисления Ozon целиком (`payload`) с ключом `ozon:accrual-by-day:{accrual_id}`, строки справочника с ключом `ozon:accrual-types:{id}` и строки рекламной статистики с ключом `ozon:ads-statistics:{campaign_id}:{sku}`, строки воронки с ключом `ozon:analytics.funnel:{sku}` и отправления с ключом `ozon:orders:{posting_number}`. Нет пачки или страницы — 404, потерянная или повреждённая страница — 502 + ERROR |
| `POST /internal/source-facts/ack` | `{batch_ids}` → пачки в `acked`, списком больше не выдаются; повтор — не ошибка |
| `POST /internal/fetch-requests` | Загрузка по запросу (отложено): `{request_id, connection_ref, resource_type, period_from, period_to}` → 202 после записи; повтор сливается в активный запрос |
| `GET /internal/fetch-status` | Состояние загрузки по кабинетам и ресурсам: пропуски, последняя успешная загрузка, текущий лимит, 429, пауза (этап 12) |
| `GET /internal/coverage?from=YYYY-MM-DD&to=YYYY-MM-DD` | Покрытие «ресурс × период → кабинетов по статусам», контракт `services/_contracts/service-coverage/v1`. По умолчанию окно M-2…конец M (МСК); окно шире 93 дней, `from > to`, кривая дата — 422 `invalid_period`. До первого снимка кабинетов — 503 `cabinets_not_ready`. Считаются только активные кабинеты с ключом Seller; без `connection_ref`, `company_id`, сумм |
| `GET /internal/snapshots/latest?connection_ref=…&resource_type=…` | Последний загруженный снимок ресурса кабинета — страницы как есть, контракт `services/_contracts/service-snapshot/v1`. Белый список — `httpapi.SnapshotResources` (сейчас `ozon.supplies`), вне него — 422; снимка нет — 404; повреждённая страница — 502 + ERROR |
| `GET /internal/fetch-requests/{id}` | `{status: queued\|fetching\|ready\|failed, progress: {periods_done, periods_total}, error_class}` |

Мапа статусов для UI Symfony: queued → «В очереди»; fetching → «Загружаем:
x/y периодов»; ready → «Готово»; failed → «Ошибка загрузки, повторим».

## Тесты и гейты

```bash
make ozon-fetcher-test   # go test -race ./...
make ozon-fetcher-vet    # go vet ./...
make ozon-fetcher-lint   # golangci-lint v2 (.golangci.yml)
```

Правила и состав гейтов — `services/go.md` «Гейты». Тулчейн-контейнеры:
`services-ozon-fetcher-dev` (golang:1.27), `services-ozon-fetcher-lint`
(golangci-lint) — compose-профиль `services`.

## План

Этапы, критерии готовности и решения Владельца —
[`docs/tasks/ozon-fetcher-ingestion/plan.md`](../../docs/tasks/ozon-fetcher-ingestion/plan.md).
