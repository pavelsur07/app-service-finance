# ai-service

Python-сервис ИИ-задач для Symfony (`docs/tasks/ai/`). Статус: ядро (этап 1),
задачи `echo`, `categorize_transactions` (этап 2, подсказки статей ДДС) и
`marketplace_source_type_draft` (черновик решения по новому коду маркетплейса,
`docs/tasks/marketplace-profit-pipeline` этап 4.3; риск high — всегда на проверку человеку),
`moysklad_store_account_suggest` (предложение счёта Баланса складу МойСклад,
`docs/tasks/moysklad-store-account-suggest`; риск medium — принимает человек). Прод —
постоянно в production; доступ компаний — админка. См. `docs/maintenance/ai-service-prod.md`.

## Запуск (dev)

```bash
make ai-service-build
docker compose --profile services up -d services-postgres
make ai-service-migrate
make ai-service-up          # API на :8181 (dev-проброс) и worker
make ai-service-lint ai-service-test ai-service-evals
```

Symfony (dev): `AI_SERVICE_BASE_URL=http://services-ai-service:8080`,
`AI_SERVICE_API_TOKEN=dev-only-ai-service-token`, компания подключена в `/admin/users` (отметка «ИИ»), затем

```bash
php bin/console app:ai-service:echo --company-id=<uuid>
php bin/console messenger:consume async_sync --limit=1
php bin/console app:ai-service:import-results
```

В dev-compose `AI_SERVICE_ROUTES_FILE=config/routes.dev.yaml` — все задачи на
модели `stub` (без ключей и сети). Категоризация:

```bash
php bin/console app:cash:ai-categorize --company-id=<uuid>
php bin/console messenger:consume async_sync --limit=1
php bin/console app:ai-service:import-results
php bin/console app:cash:ai-categorize-stats --company-id=<uuid>
```

## Evals категоризации

Наборы — `evals/categorize_transactions/` (синтетический) и `history/<имя>/`
(из истории ручных категоризаций). Золотой набор из истории:

```bash
php bin/console app:cash:ai-eval-export --company-id=<uuid> > export.json   # ПДн в открытом виде, не коммитить
python -m ai_service evals-import export.json --name <имя> --redact <название> [--redact <бренд>]  # обезличивание; результат просмотреть
python -m ai_service evals-compare [--models a/m,b/m] [--sets synthetic,history/<имя>] [--examples] [--history] [--prompt v5]
```

`evals-compare` гоняет каждую модель отдельно через тот же pipeline пачками по
50 и печатает таблицу «модель × точность × стоимость × задержка»; цены —
`config/prices.yaml` (₽ за 1 млн токенов), без токена шлюза модели маршрута не
вызываются (`--models stub/categorize --routes config/routes.dev.yaml` — без сети).
Под таблицей — разбивка ошибок каждой модели: 15 частых пар «ожидали → ответ
модели» по путям статей, доля от кейсов ожидаемой статьи и до трёх id кейсов
(`набор:кейс`) — найти операцию в `cases.jsonl` и отличить ошибку модели от
непоследовательной ручной разметки. Сбой пачки в разбивку не входит.
С `--examples` пачка получает примеры разнесения, как в проде (`examples`, текущий промпт задачи): для каждой
операции — до трёх других размеченных кейсов набора с тем же контрагентом или общими словами
назначения; сам кейс в примеры не попадает. Сравнение «с примерами / без» — два прогона.
С `--history` операция получает историю контрагента (`history`): до трёх статей размеченных кейсов
набора вне её пачки с тем же контрагентом и направлением, по убыванию числа; кейсы той же пачки в неё
не входят, как неразнесённые операции в проде.
`--prompt vN` гоняет промпт, который ещё не стал текущим: так новая версия сравнивается с прежней до
включения в проде. Набор истории собран по N последних операций на статью, история в нём чище боевой.
Модели прод-маршрутов отвечают только через шлюз, то есть только с app-сервера
(в контейнере `ai-service`; наборы — в образе, `AI_SERVICE_EVALS_DIR=/app/evals`).

## Провайдеры — через шлюз ИИ

`config/routes.yaml`: `openai`, `deepseek`, `kimi` с `base_url`
`https://ai.vashfindir.ru/<провайдер>/v1` и одним токеном `AI_GATEWAY_TOKEN`;
ключи провайдеров — только на шлюзе (`gateway/README.md`). Задан
`AI_SERVICE_LLM_GATEWAY_URL` (в проде — всегда) → провайдер с `base_url` мимо
шлюза или без него не загружается: `api`, `worker` и команды с моделями выходят с 2.

`extra_body` провайдера — поля, которые OpenAI-совместимый адаптер добавляет в тело
запроса (у `deepseek` — `thinking: {type: disabled}`: `deepseek-flash` по умолчанию
«размышляет»). `model`, `messages`, `max_tokens`, `temperature` в нём запрещены.

```bash
python -m ai_service gateway-check   # бесплатно: /models с токеном → 200, без → 401, по провайдеру маршрутов
python -m ai_service llm-ping        # платно (доли копейки): «ok» одним словом, max_tokens 5
```

Обе — без БД, трассы не пишут; выход 0, только если ответили все провайдеры
маршрутов; строки `<провайдер>: ok …` / `<провайдер>: fail <код>`, без токена и
текста ответа.

## Команды образа

`python -m ai_service api | worker | migrate | cleanup-traces | evals-import | evals-compare | gateway-check | llm-ping`.

## Переменные окружения

| Переменная | Назначение |
|---|---|
| `AI_SERVICE_DB_DSN` | PostgreSQL, БД `ai_service`, роль `svc_ai_service` |
| `AI_SERVICE_API_TOKEN` | токен «Symfony → сервис», ≥ 16 символов |
| `AI_SERVICE_ROUTES_FILE` | маршруты задач (по умолчанию `config/routes.yaml`) |
| `AI_SERVICE_WORKER_*`, `AI_SERVICE_TRACE_TTL_DAYS`, `AI_SERVICE_LLM_*` | аренда, попытки, бэкофф, TTL трасс, таймаут и повторы LLM (`config.py`) |
| `AI_GATEWAY_TOKEN` | токен шлюза ИИ для провайдеров `routes.yaml`; пусто — провайдеры выключены |
| `AI_SERVICE_LLM_GATEWAY_URL` | URL шлюза; задан — `base_url` провайдеров обязаны начинаться с него |
