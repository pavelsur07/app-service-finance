# PROD-доступ агентов

Модель одобрений — `AGENTS.md` §3.2–3.3 и §9. Этот файл — канонический
источник по самому доступу: правила, wrappers, allowlist, формы вызова.

## Правила доступа

- Ожидаемый SSH-алиас — `vf-prod-codex`, пользователь `codex-prod`. Root-доступ
  для работы агента не используется.
- Пользователя агента не добавлять в группу `docker`; никакого произвольного
  `sudo docker`, `docker exec` или привилегированного шелла.
- Только три wrapper'а плюс `codex-cgroup`:
  `sudo /usr/local/bin/codex-docker-ps`, `sudo /usr/local/bin/codex-psql-ro`,
  `sudo /usr/local/bin/codex-console <allowed-symfony-command> ...`.
- Нет нужной команды в wrapper — STOP и запрос узкого wrapper'а или ручного
  запуска Владельцем. Обходить ограничение более широким Docker/sudo нельзя.
- Production IP, ключи, пароли, токены и значения окружения не печатать и не
  коммитить.
- Логи приложения, воркеров и scheduler — в stdout/stderr контейнера, ротация у
  Docker; cron-перенаправлений в файлы хоста не добавлять. Ручные артефакты:
  `/var/log/app-service-finance/maintenance/` — сохраняемые логи,
  `/var/backups/app-service-finance/` — бэкапы,
  `/var/tmp/app-service-finance.*` — временные аудиты. Никогда не писать в
  `/root` или чужой home и не использовать относительный путь вывода. Создание
  этих путей, установка logrotate, перенос или удаление файлов — production
  mutation с отдельным одобрением. Подробности —
  `docs/maintenance/production-logging.md`.

## Канонические формы вызова

Вызывать wrappers только в этих формах. Правила `permissions.allow` в `.claude/settings.local.json` написаны под них; любое отклонение — другой алиас, потерянный `sudo`, одинарные кавычки вместо двойных — под правило не подпадает и снова упирается в запрос разрешения.

```bash
ssh -o BatchMode=yes vf-prod-codex "sudo /usr/local/bin/codex-psql-ro -c \"SELECT ...;\"" < /dev/null
ssh -o BatchMode=yes vf-prod-codex "sudo /usr/local/bin/codex-docker-ps" < /dev/null
ssh -o BatchMode=yes vf-prod-codex "sudo /usr/local/bin/codex-console <allowed-command> ..." < /dev/null
ssh -o BatchMode=yes vf-prod-codex "sudo /usr/local/bin/codex-cgroup" < /dev/null
ssh -o BatchMode=yes vf-prod-codex "sudo /usr/local/bin/codex-cgroup <container>" < /dev/null
```

Обязательные элементы формы:
- алиас ровно `vf-prod-codex`; `vf-prod` — root-доступ, он под `ask` и для работы агента не используется;
- `-o BatchMode=yes` — без интерактивных запросов пароля;
- удалённая команда в двойных кавычках, SQL внутри — в экранированных двойных;
- обязательный префикс `sudo` и полный путь `/usr/local/bin/...`;
- `< /dev/null` на конце — без закрытого stdin `codex-psql-ro` не отдаёт результат и вызов висит до таймаута;
- допускается префикс `timeout <ms|s>` перед `ssh`.

## Где `codex-console` выполняет команду

С 2026-09-06 wrapper запускает команду в **одноразовом** контейнере:

```bash
docker compose -f <compose> run --rm --no-deps -T site-php-cli bin/console <cmd> ...
```

Раньше он делал `docker exec` внутрь живого `site-messenger-worker-sync`. У того cgroup
256M, поэтому тяжёлая ad-hoc команда получала SIGKILL от kernel OOM-killer вместо
понятного PHP-фатала, а пока она работала — делила память и PID-неймспейс с работающим
консьюмером очереди `async_sync`. Теперь она изолирована и получает 1536M, а контейнер
исчезает после завершения. Разбор — `docs/tasks/scheduler-memory-limit/task.md`.

Практические следствия для агента:

- Команда не может уронить очередь `async_sync` и не задерживает её сообщения.
- Первый запуск чуть медленнее: контейнер создаётся, а не переиспользуется.
- Секреты на диск по-прежнему не пишутся: wrapper восстанавливает переменные подстановки
  из окружения уже работающих контейнеров в момент вызова.
- Формы вызова из предыдущего раздела **не изменились** — меняется только то, что
  происходит на проде после `sudo /usr/local/bin/codex-console`.

Референсные копии wrapper'ов — `docs/maintenance/codex-console.sh` и
`docs/maintenance/codex-cgroup.sh`. Они не применяются автоматически: файлы на проде
обновляет только Владелец, он же правит sudoers.

Правка, сделанная сразу на проде, обязана вернуться в референсную копию тем же
днём. Иначе копия отстаёт молча, и следующая установка её поверх **снимает**
разрешения, добавленные в обход: так 09.09.2026 из-под установки чуть не выпал
`app:inventory:unmapped-stock-check`, живший на проде с 07.09 и в репозиторий не
попавший. Перед установкой всегда сверять, а не накатывать вслепую:

```bash
scp docs/maintenance/codex-console.sh vf-prod:/tmp/codex-console.new
ssh vf-prod 'diff -u /usr/local/bin/codex-console /tmp/codex-console.new'
```

Расхождение где-либо, кроме намеренно добавляемого блока, — сигнал сначала
починить копию.

## Ручная диагностика Владельца

Provisioner `./provision-vf-prod-deploy.sh` запускает только Владелец с машины,
для которой разрешён source IP. Claude Code/Codex этот скрипт не запускает.

Отдельный пользователь `deploy` и wrapper `/usr/local/bin/deploy-diagnostics`
предназначены только для ручной диагностики Владельцем. Claude Code/Codex не
использует этот аккаунт и не подменяет им ограниченный путь `vf-prod-codex`.

Канонические ручные формы для Владельца:

```bash
ssh -o IdentitiesOnly=yes -i ~/.ssh/vf_prod_deploy -l deploy vf-prod
sudo /usr/local/bin/deploy-diagnostics ps
sudo /usr/local/bin/deploy-diagnostics images
sudo /usr/local/bin/deploy-diagnostics logs <container> --tail=500 --since=10m --timestamps
sudo /usr/local/bin/deploy-diagnostics psql -c "SELECT ..."
```

`deploy-diagnostics psql` сам закрывает stdin для `codex-psql-ro`; добавлять
перенаправление вручную при интерактивном запуске не требуется.

Если агент запущен в песочнице Bash, эти формы висят на connect молча: исходящий TCP глушится, и
вместо `Connection refused` не приходит ничего до таймаута. Признак именно песочницы, а не прода —
`ssh -o BatchMode=yes vf-prod-codex "true"` тоже не завершается. Лечится запуском конкретного
wrapper-вызова вне песочницы (в Claude Code — `dangerouslyDisableSandbox` у этого вызова Bash);
расширять права в `settings.local.json` для этого не нужно и нельзя.

Диагностику `ssh -vv` снимать в файл, а не в пайп: при срабатывании `timeout` буферизованный вывод
пайпа теряется и видно только `Terminated`. Вывод прогонять через
`sed -E 's/([0-9]{1,3}\.){3}[0-9]{1,3}/<PROD-IP>/g'` — production IP не печатать и не коммитить.

Модель разрешений: приоритет `deny > ask > allow`. Широкий паттерн в `ask` перекрывает любые `allow`, поэтому маски вида `Bash(*ssh*vf-prod*)` в `ask` запрещены — они накрывают и `vf-prod-codex`. Ограничения на стороне прода (непривилегированный пользователь, allowlist внутри wrapper, роль БД `codex_ro`) остаются единственной настоящей защитой; правила в settings только убирают лишние запросы.

Read-only проверки можно выполнять после запроса Владельца на PROD-проверку:
- Docker process/status через `codex-docker-ps`.
- Messenger stats через `codex-console messenger:stats`.
- Marketplace category status через `codex-console app:ingestion:marketplace-categories:status`.
- Ozon preview/verification через `codex-console`.
- Живость SMTP через `codex-console app:mailer:healthcheck` — SMTP handshake с AUTH, письмо не отправляется, данные не меняются. Мутирующего режима и флагов у команды нет. Учитывать: сбой пишет `error` и заводит issue в GlitchTip, поэтому ручной прогон при мёртвой почте создаёт алерт.
- Сверка строк разбивки ДДС через `codex-console app:cash:verify-transaction-splits` — только чтение, ненулевой exit code при расхождении. Wrapper запрещает этой команде любые аргументы.
- Гейт справочников через `codex-console app:directories:integrity-check` (cron 07:37) — только чтение: соседние статьи ОПиУ, ДДС и Баланса с одинаковым названием; аргументы запрещены, exit 1 — штатный результат гейта. В боевой wrapper устанавливает Владелец.
- Гейт канала фактов через `codex-console app:source-facts:health-check` (cron 09:10) — только чтение: пачки `sf_batch` в карантине и потоки без применённых пачек; к сервисам не ходит, аргументы запрещены, exit 1 — штатный результат гейта, проблемы уходят в GlitchTip. В боевой wrapper устанавливает Владелец.
- Гейт очереди `failed` через `codex-console app:messenger:failed-queue-check` (cron 07:32) — только чтение: агрегатный SELECT по `messenger_messages` (глубина, возраст самого
  старого, разбивка по классу без `unserialize`); ничего не retry, не remove и не ack, внешних вызовов нет. Wrapper запрещает любые аргументы. **Ненулевой exit code — штатный
  результат гейта** (ERROR: самое старое сообщение ≥ 12 ч или в очереди ≥ 10), а не ошибка wrapper'а; ERROR уходит `logger->error('Messenger failed queue unhealthy')` →
  Monolog → GlitchTip, поэтому ручной прогон при неразобранной очереди заводит/обновляет issue. Мутации очереди (`messenger:failed:retry|remove`) остаются отдельным §3.3.
- Read-only SQL через `codex-psql-ro` и роль БД `codex_ro`.
- Память cgroup контейнеров через `codex-cgroup`: без аргумента — таблица
  `LIMIT / CURRENT / PEAK / PEAK% / OOM_KILL` по всем работающим, с именем
  контейнера — подробности и полный `memory.events`. Нужен для подбора лимитов
  памяти: `memory.peak` даёт high-water mark одним чтением, без сэмплирования
  `docker stats`. Не использует `docker exec` — внутри контейнеров не запускается
  ни один процесс, всё читается с хоста через cgroupfs. `memory.peak` обнуляется
  при пересоздании контейнера, то есть при каждом деплое.

Перед выполнением команд, которые меняют данные, обрабатывают очереди, вызывают внешние API или меняют состояние приложения, нужно явное подтверждение Владельца непосредственно перед запуском:
- `messenger:consume`.
- Любая команда с `--execute`.
- `app:cash:backfill-transaction-splits --execute` — переносит категорию ДДС в строки разбивки. Wrapper допускает у неё только пустой список аргументов или ровно `--execute`, другие флаги отвергает. Без `--execute` команда read-only и только считает объём. Запускать в тихом окне с остановленными воркерами, после бэкапа `cash_transaction`, и сверять результат `app:cash:verify-transaction-splits`.
- `messenger:failed:remove <id> [--force]` — безвозвратно удаляет сообщение из failed-очереди. Wrapper требует первым аргументом только числовой id и допускает единственный дополнительный флаг `--force`; `--all` отвергается, поэтому очередь целиком снести нельзя. До удаления посмотреть на цель: класс сообщения и текст ошибки читаются через `codex-psql-ro` из `messenger_messages`. Удаление выбрасывает задачу, а не выполняет её.
- `app:marketplace:ozon-financial-reports:sync` — ставит в `async_sync` загрузку
  начислений Ozon через `/v1/finance/accrual/by-day` за скользящее окно дней по
  всем активным seller-подключениям: внешние вызовы Seller API и запись
  `marketplace_raw_documents` с `document_type = accrual_by_day`. Замена
  `ozon-daily-sync`, чей источник Ozon снял 09.09.2026. Идемпотентна: документ
  дня обновляется, дубль не создаётся.

  Wrapper проверяет форму аргументов, а не только имя: `--days-back` задаёт
  объём работы и число обращений к API, поэтому допускается лишь строгий
  числовой вид `--days-back=N` (1–3 цифры, без ведущего нуля); диапазон 1..365
  проверяет сама команда. Допускается также `--company-id=<uuid>` — прогон по
  одному кабинету для пилота и перезалива. Кроме них проходят только служебные
  флаги Symfony.

  **Переходное ограничение до 22.09.2026.** Дни по 07.09.2026 включительно уже
  покрыты документами снятого формата v3, и их продажи лежат в
  `marketplace_sales`. Документы by-day с ними не конфликтуют — у by-day свой
  `document_type`, — но нормализованные строки не разводятся: уникальность
  `marketplace_sales` стоит на `external_order_id`, а ключи у путей разные
  (`posting_number` против `ozon-accrual-{posting}-product-{i}`). День,
  обработанный из обоих документов, даст двойной учёт продаж. Поэтому окно
  запускать так, чтобы оно не доставало до 07.09 и раньше. Граница проверяется
  самой командой (`EARLIEST_SAFE_DAY = 2026-09-08`): запрос, достающий раньше,
  отвергается целиком, а не обрезается молча. Умолчание — 2 дня, крон ходит с
  ним же.

  Имя парное к `wb-financial-reports:sync` — та же работа для другого
  маркетплейса. Сегмент `ozon-accrual:` намеренно не используется: под ним живут
  пятнадцать команд Ingestion, и одноимённый сегмент под другим префиксом
  читался бы в этом файле как та же семья.

  967 документов v3 переобрабатываются процессорами по сохранённому сырью —
  загрузчик v3 для этого не нужен.

- `app:marketplace:ozon-financial-reports:freshness-check` — read-only гейт под
  ту же загрузку: у каждого активного seller-подключения обязан быть документ
  начислений за вчера. Ничего не пишет и во внешний API не ходит, поэтому
  запускается как рутинная проверка, без отдельного одобрения. Ненулевой exit
  code — рабочий сигнал команды: загрузка встала сейчас. Починка под гейт —
  `ozon-financial-reports:sync`, её окно вчерашний день покрывает.

- `app:marketplace:ozon-reconciliation:run --company-id=<uuid> --month=YYYY-MM` —
  сверка с Ozon за месяц одной компании (вкладка «Сверка Ozon»). Учёт и сырые
  данные не меняет, во внешний API не ходит, но **пишет снимки** в
  `marketplace_ozon_reconciliation_*`, поэтому на проде это мутация: запуск — по явной
  просьбе Владельца (`AGENTS.md` §3.3). В референсной копии `codex-console.sh` команда
  разрешена с обязательными `--company-id` (UUID) и `--month` (YYYY-MM), других
  аргументов нет; на проде wrapper обновляет только Владелец, сверив копию с файлом.
  `ozon-reconciliation:check` в wrapper намеренно не добавлен — это ночной обход всех
  компаний (cron 07:10 в контейнере scheduler).

- `app:marketplace:ozon-realization-poll` (cron каждый час, `:17`) — опрос и автозагрузка «Реализации» Ozon в окне 18:00 МСК 1-го — 8-е число; пишет сырой документ и статус пары,
  ставит обработку (строки `marketplace_ozon_realizations`, пересчёт сверки). Мутирует прод, в `codex-console` не добавлен. `app:marketplace:ozon-realization-check`
  (cron 07:20, с 9-го по 16-е) — read-only гейт; при красном: у кого нет отчёта, видно в выводе (`MISSING company … : <статус>`); починка — ручная загрузка отчёта
  (синхронизация подключения или `ozon-realization-sync --company-id --year --month` по просьбе Владельца) либо обновление ключа при `auth_failed`.

- `app:marketplace:ozon-realization-catchup [--months-back=3] [--limit=5] [--dry-run]` (cron 05:30) — догоняющая обработка загруженных, но не применённых «Реализаций» последних месяцев;
  `--dry-run` показывает, что было бы поставлено. Применение пишет строки реализации в учёт, поэтому в `codex-console` не добавлен. `app:marketplace:ozon-realization-unapplied-check`
  (cron 07:25) — read-only гейт «загружена больше суток назад, но не применена».

- `app:marketplace:wb-costs:unrecognized-check [--days-back=N]` — read-only гейт
  нераспознанных затрат WB: за окно N дней (по умолчанию 14, как
  `--refresh-days-back` ночного orchestrate, максимум 90) у активных
  seller-подключений не должно быть операций, которые не поддерживает ни один
  калькулятор. Читает счётчики `unprocessed_cost_types` документов, не `raw_data`.
  Печатает компанию, название операции, число строк и документов, а в конце
  покрытие и строку `costs not processed count` — документы без отработавшего
  шага `costs`, у них нулевой счётчик ничего не доказывает (предупреждение, не
  ошибка). Ненулевой exit code — рабочий сигнал: появился новый тип операции.
  Запускается как рутинная проверка, без отдельного одобрения. Починка под
  гейт — калькулятор и `app:marketplace:reprocess` по компании и периоду.
  Документы старше окна гейт не краснят.

- `app:marketplace:sale-mapping:apply-default --company-id=<uuid>|--all [--marketplace=ozon|wildberries] [--execute]` —
  базовый маппинг продаж и возвратов в ОПиУ, те же экшены, что у кнопки «Настроить
  автоматически» (`/marketplace/pl-mappings/default/apply`). `--all` — все активные
  SELLER-подключения Ozon и WB; без `--marketplace` — маркетплейсы подключений компании.
  Без `--execute` — read-only предпросмотр; с `--execute` пишет `marketplace_sale_mappings`:
  создаёт только недостающие правила, существующие (в т. ч. отключённые) не трогает.
  Отсутствующая или не-`LEAF_INPUT` статья ОПиУ блокирует свою пару «компания × маркетплейс»,
  остальные пары применяются; exit 1, если заблокирована хоть одна. Предпросмотр — без
  отдельного одобрения; запуск с `--execute` — отдельное одобрение Владельца по AGENTS.md §3.3.

- `app:marketplace:month-preliminary-rebuild --company-id=<uuid> --marketplace=ozon|wildberries --month=YYYY-MM --stage=sales_returns|costs [--execute]` —
  предварительное закрытие одного этапа за любой прошедший или текущий месяц, тот же
  `RebuildPreliminaryForPeriodAction`, что у ночного cron (тот берёт только текущий месяц).
  Без `--execute` — read-only preflight и что сделает пересборка, exit 1 при блокирующих
  ошибках; с `--execute` выполняется синхронно, без очереди: предварительно закрытый этап
  переоткрывается, документ ОПиУ пересоздаётся, итоговый статус печатается. Финально
  закрытый этап не трогается (exit 1). Запуск без опций через wrapper запрещён. Предпросмотр —
  без отдельного одобрения; `--execute` — отдельное одобрение Владельца по AGENTS.md §3.3.

- `app:marketplace:cost-pl-mapping:apply-default --company-id=<uuid> --marketplace=ozon|wildberries [--execute]` —
  базовый маппинг затрат в ОПиУ для одной компании, те же экшены, что у кнопки
  `/marketplace/cost-pl-mapping/default/apply`. Без `--execute` — read-only
  предпросмотр (рутинная проверка); с `--execute` пишет
  `marketplace_cost_pl_mappings`: создаёт недостающие и заполняет пустые
  правила, ручные не перезаписывает. Отсутствующая или не-`LEAF_INPUT`
  категория ОПиУ блокирует запись целиком, exit 1. Wrapper пропускает только
  `--company-id` в форме UUID, `--marketplace` из двух значений, `--execute` и
  служебные флаги. Предпросмотр — без отдельного одобрения; запуск с
  `--execute` — отдельное одобрение Владельца по AGENTS.md §3.3.

- `app:finance:repair-pl-tree-19621cff [--execute]` — одноразовый ремонт дерева ОПиУ
  компании 19621cff по базовому шаблону маркетплейса (`docs/tasks/vumjoy-pl-tree-repair/plan.md`):
  правила продаж и затрат, проценты кредитов, статья ДДС «Дивиденды», перенос операций из
  старых статей с пересчётом регистра за их дни, структура дерева. Одна транзакция по ID,
  сверенным 29.10.2026; расхождение с ожидаемым или изменение расчётного итога дня — откат
  целиком, exit 1; расхождение хранимого регистра с пересчётом выводится строкой «ВНИМАНИЕ».
  Предпросмотр держит блокировку регистра компании до отката — не запускать в 04:30–04:50. Документы маркетплейса текущего месяца не трогает: их пересобирает
  оперативное закрытие 04:45; статьи, занятые ими, удаляет повторный запуск после него. Без
  `--execute` — предпросмотр с откатом; запуск с `--execute` — отдельное одобрение Владельца по
  AGENTS.md §3.3. После применения команда и блок wrapper'а удаляются.

- `app:finance:pl-tree:apply-default <companyId> [--execute]` — базовый шаблон
  дерева ОПиУ (`config/finance/default_pl_tree.json`) для одной компании, тот же
  `ImportPLCategoryTreeAction`, что у экрана `/pl-categories/import?source=template`.
  Без `--execute` — read-only план (`create …` и `similar …` по узлам и итог
  `plan (dry run): create N, keep existing M, similar S; company roots recognized K of R`),
  рутинная проверка; дерево, в котором шаблон опознал меньше половины корневых статей, —
  отказ, exit 1 (второе дерево не строится); с
  `--execute` пишет `pl_categories`: создаёт недостающие узлы, существующие не
  меняет. Конфликт с деревом компании (например, код шаблонной группы у её
  листа) блокирует запись целиком, exit 1. Wrapper пропускает ровно один
  позиционный UUID компании, `--execute` и служебные флаги. Предпросмотр — без
  отдельного одобрения; запуск с `--execute` — отдельное одобрение Владельца по
  AGENTS.md §3.3.

- `app:marketplace:reprocess <companyId> wildberries|ozon <periodFrom> <periodTo> [--only=all|sales_report|realization] [--dry-run]` —
  переобработка raw-документов WB за период, тот же
  `ReprocessMarketplacePeriodAction`, что у кнопки UI: sales, returns и costs
  пересоздаются, строки, уже связанные с ОПиУ, сохраняются (счётчики
  `partial_steps` и `linked_rows_preserved` в выводе). Пишет `marketplace_costs`
  и sales/returns — запуск без `--dry-run` отдельное одобрение Владельца по
  AGENTS.md §3.3, по одной компании. Wrapper пропускает ровно четыре
  позиционных аргумента по порядку (UUID, `wildberries` или `ozon`, две даты
  `Y-m-d`), `--only=all|sales_report|realization`, `--dry-run` и служебные
  флаги. Ozon добавлен Владельцем 07.10.2026 (установлено на прод, md5 сверен).
  У Ozon команда берёт только `sales_report` и `realization`; документы by-day
  (`accrual_by_day`) она не обрабатывает. `--dry-run` самой команды ничего не
  считает, а лишь печатает заголовок — предпросмотром объёма не служит.

- `app:marketplace:ozon-daily-sync` — **удалена 23.09.2026** вместе с цепочкой
  `/v3/finance/transaction/list` (`docs/tasks/marketplace-ozon-v3-removal/`).
  Из референсного `codex-console.sh` убрана 25.09.2026; в боевом wrapper'е
  строка живёт до его следующей установки Владельцем. Вызов безвреден —
  Symfony ответит `command not defined`. Замена — `ozon-financial-reports:sync`
  выше.
- Repair, prune, backfill, rebuild, refresh, maintenance.
- SQL write (`INSERT`, `UPDATE`, `DELETE`, DDL, migrations).
- Изменения production Docker, workers, scheduler, queues, secrets, config, deploy.

## Настройка алиаса на новой машине

Алиас `vf-prod-codex` живёт только в `~/.ssh/config` конкретной машины и в репозиторий не попадает.
Без него все формы выше падают ещё до аутентификации. Проверено 2026-09-03 на машине агента.

Блок конфига (IP и ключ не коммитить):

```
Host vf-prod-codex
    HostName <PROD-IP>
    User codex-prod
    IdentityFile ~/.ssh/vf-prod-codex
    IdentitiesOnly yes
```

Обязательно:
- пользователь ровно `codex-prod` — sudoers-правило `/etc/sudoers.d/codex-prod` выдано именно ему.
  Пользователь `codex` на проде не существует; если завести его, вход по ключу заработает, а
  `sudo` будет просить пароль, и wrappers останутся недоступны;
- ключ — отдельная пара `~/.ssh/vf-prod-codex` с правами `600`, не личный `id_ed25519`;
- `IdentitiesOnly yes`, чтобы ssh не перебирал чужие ключи и не упирался в лимит попыток.

Агент работает только через `vf-prod-codex`. Root-алиас `vf-prod` для работы агентов не
используется ни в каком виде: ни для проверок, ни для настройки, ни для «одной быстрой команды».
Он существует для Владельца; в `settings.local.json` он под `ask`, и агент не запрашивает на него
разрешение. Публичный ключ в `authorized_keys` пользователя `codex-prod` добавляет Владелец из
своего терминала. Команда для него:

```bash
ssh vf-prod 'H=$(getent passwd codex-prod | cut -d: -f6) && mkdir -p "$H/.ssh" && cat >> "$H/.ssh/authorized_keys" && chown -R codex-prod:codex-prod "$H/.ssh" && chmod 700 "$H/.ssh" && chmod 600 "$H/.ssh/authorized_keys"' < ~/.ssh/vf-prod-codex.pub
```

Проверка настройки — одна команда, она же первый вызов в сессии перед любой PROD-проверкой:

```bash
timeout 20 ssh -o BatchMode=yes vf-prod-codex "sudo -n /usr/local/bin/codex-docker-ps" < /dev/null
```

Диагностика по тексту ошибки — они различимы, лечить наугад не нужно:

| Симптом | Причина | Кто чинит |
|---|---|---|
| `Could not resolve hostname vf-prod-codex` | Блока `Host vf-prod-codex` нет в `~/.ssh/config` | Владелец на машине агента |
| `Permission denied (publickey,password)` | Ключ не прописан в `authorized_keys` у `codex-prod` | Владелец на проде |
| `sudo: a password is required` | Вход под другим пользователем, sudoers выдан `codex-prod` | Поправить `User` в алиасе |
| Висит до таймаута, `"true"` тоже висит | Песочница Bash глушит исходящий TCP | Вызов вне песочницы, см. выше |
| Висит только `codex-psql-ro` | Потерян `< /dev/null` | Поправить форму вызова |

Отказ по любой строке — не STOP-условие: доделать остальное и отдать Владельцу точную команду.

## Добавление PROD-разрешений

Если нужной команды нет в wrapper:
1. Описать точную production operation и зачем она нужна.
2. Классифицировать: read-only, mutating/processing, dangerous/general.
3. STOP и получить отдельное одобрение Владельца на изменение production permission. По умолчанию изменение применяет Владелец/DevOps; Codex меняет wrapper только по явному поручению для этой точной операции.
4. Allowlist должен проверять точное имя команды и допустимые аргументы/флаги; одного имени недостаточно, если команда имеет read-only и mutating режимы.
5. Не расширять sudoers и не выдавать прямой Docker-доступ.
6. Проверить wrapper: `bash -n /usr/local/bin/codex-console`.
7. Проверить от restricted user: `sudo -u codex-prod sudo /usr/local/bin/codex-console <command> --help` или другой безопасный read-only вызов.
8. Durable policy changes фиксировать в этом файле; временные one-off разрешения не документировать как постоянные.

Запрещено добавлять dangerous/general permissions: arbitrary shell, arbitrary `docker exec`, unrestricted `docker`, write-capable `psql`, file editing on production, package installation. Для one-off production writes предпочтителен временный narrowly scoped wrapper, который Владелец удаляет после использования.

---
