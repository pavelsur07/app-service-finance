#!/usr/bin/env bash
set -euo pipefail

# codex-console — запуск разрешённых Symfony-команд на проде.
#
# Команда выполняется в ОДНОРАЗОВОМ контейнере site-php-cli
# (`docker compose run --rm`), а не через `docker exec` в живой воркер:
#
#   * у site-messenger-worker-sync cgroup 256M, поэтому тяжёлая ad-hoc команда
#     получала SIGKILL от kernel OOM-killer (GlitchTip issue 262) вместо
#     понятного PHP-фатала; у site-php-cli лимит 1536M;
#   * ad-hoc команда больше не делит память с живым консьюмером async_sync
#     и не может его уронить;
#   * `run` соблюдает deploy.resources.limits из compose и игнорирует
#     container_name, поэтому одновременные вызовы не конфликтуют именами.
#
# Секреты на диск не пишутся. Переменные подстановки для compose
# восстанавливаются в момент вызова из окружения уже работающих контейнеров
# и живут только в памяти этого процесса. IMAGE_TAG compose берёт из .env сам.

ENV_SOURCE_PHP="site-php-fpm"
ENV_SOURCE_PG="symfony-postgres"
RUN_SERVICE="site-php-cli"

# Переменные, чьё имя в compose совпадает с именем env внутри php-контейнера.
# Необязательные могут отсутствовать — в compose у них заданы дефолты.
PHP_ENV_VARS=(
    APP_SECRET
    SENTRY_DSN
    SENTRY_RELEASE
    HEALTH_CHECK_TOKEN
    APP_ENCRYPTION_FALLBACK_KEY
    APP_ENCRYPTION_KEYS_JSON
    APP_ENCRYPTION_CURRENT_KEY_VERSION
    APP_OBJECT_STORAGE_S3_ACCESS_KEY
    APP_OBJECT_STORAGE_S3_SECRET_KEY
    FEATURE_FUNDS_AND_WIDGET
    WB_LEGACY_RECONCILE_ENABLED
    TELEGRAM_WEBHOOK_URL
    TELEGRAM_WEBHOOK_SECRET
    TELEGRAM_API_BASE_URL
)

cmd="${1:-}"
shift || true
case "$cmd" in
  messenger:stats) ;;
  messenger:consume) ;;
  app:daily-balance:recalc) ;;
  app:ingestion:marketplace-categories:status) ;;
  app:ingestion:ozon-accrual:daily-maintenance) ;;
  app:ingestion:ozon-accrual:verify-rolling-refresh) ;;
  app:ingestion:ozon-accrual:preview-normalization) ;;
  app:ingestion:ozon-accrual:prune-stale-projection) ;;
  app:ingestion:ozon-accrual:rolling-refresh) ;;
  app:cash-auto-rules:assign-general-cfo) ;;
  app:mailer:healthcheck) ;;
  app:inventory:stock-freshness-check) ;;
  app:cash:verify-transaction-splits)
    if [ "$#" -ne 0 ]; then echo "Arguments not allowed for $cmd" >&2; exit 2; fi
    ;;
  app:cash:backfill-transaction-splits)
    case "${1:-}" in
      "") ;;
      --execute)
        if [ "$#" -ne 1 ]; then echo "Only --execute is allowed for $cmd" >&2; exit 2; fi
        ;;
      *) echo "Argument not allowed for $cmd: ${1}" >&2; exit 2 ;;
    esac
    ;;
  app:marketplace:ozon-financial-reports:sync)
    # Мутирующая: диспатчит SyncOzonAccrualByDayMessage за окно дней для всех
    # активных Ozon seller-подключений. Ходит во внешний API и пишет
    # marketplace_raw_documents, поэтому запуск — отдельное одобрение Владельца
    # по AGENTS.md §3.3.
    #
    # Имя парное к wb-financial-reports:sync — та же работа для другого
    # маркетплейса. Сегмент ozon-accrual: не используется: под ним пятнадцать
    # команд Ingestion, и одноимённый сегмент под другим префиксом читался бы
    # здесь как та же семья.
    #
    # Замена app:marketplace:ozon-daily-sync: его источник
    # /v3/finance/transaction/list Ozon снял 09.09.2026, команда удалена из
    # приложения 23.09.2026 (PR #2505) и из allowlist.
    #
    # Форма аргументов проверяется, а не только имя: --days-back задаёт объём
    # работы и обращений к API, поэтому допускается лишь строгий числовой вид.
    # Диапазон значения проверяет сама команда (1..365).
    for arg in "$@"; do
      case "$arg" in
        --no-interaction|-n|--quiet|-q) ;;
        --days-back=[1-9]|--days-back=[1-9][0-9]|--days-back=[1-9][0-9][0-9]) ;;
        --company-id=[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]) ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    ;;
  app:ingestion:ozon-performance:search-promo-orders-summary)
    # Read-only: сводка по дням сохранённого отчёта по заказам «Оплаты за заказ»
    # Ozon (читает S3 и ingest_raw_records, во внешний API не ходит, ничего не
    # пишет; номера заказов не печатает). Для сверки с начислениями Ozon (10.11.2026).
    for arg in "$@"; do
      if [[ "$arg" =~ ^--company-id=[0-9a-f-]{36}$ ]]; then :
      elif [[ "$arg" =~ ^--(from|to)=[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    ;;
  app:ingestion:ozon-performance:campaigns-probe)
    # Read-only исследование: все кампании Ozon Performance кабинета любых типов
    # (один GET /api/client/campaign, без названий) и их расход из сохранённого
    # отчёта expense. Ничего не пишет (11.11.2026, этап 3 docs/tasks/ozon-cpo-orders).
    for arg in "$@"; do
      if [[ "$arg" =~ ^--company-id=[0-9a-f-]{36}$ ]]; then :
      elif [[ "$arg" =~ ^--(from|to)=[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then :
      # --campaign: живые read-only запросы по кампании, в т.ч. отчёт по заказам (12.11.2026, этап 4).
      elif [[ "$arg" =~ ^--campaign=[0-9]{1,20}$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    ;;
  app:marketplace:ozon-financial-reports:freshness-check)
    # Read-only гейт: проверяет, что у каждого активного seller-подключения есть
    # документ начислений за вчера. Ничего не пишет и во внешний API не ходит,
    # поэтому запускается как рутинная проверка, без отдельного одобрения.
    #
    # Ненулевой exit code — рабочий сигнал этой команды, а не сбой wrapper'а.
    for arg in "$@"; do
      case "$arg" in
        --no-interaction|-n|--quiet|-q) ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    ;;
  app:marketplace:wb-costs:unrecognized-check)
    # Read-only гейт: нераспознанные операции затрат WB за окно последних N дней
    # у активных seller-подключений. Читает счётчики документов, ничего не пишет
    # и во внешний API не ходит, поэтому запускается как рутинная проверка, без
    # отдельного одобрения. Ненулевой exit code — рабочий сигнал команды: найден
    # новый тип операции, а не сбой wrapper'а.
    for arg in "$@"; do
      case "$arg" in
        --no-interaction|-n|--quiet|-q) ;;
        --days-back=[1-9]|--days-back=[1-9][0-9]) ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    ;;
  app:marketplace:perf-report)
    # Read-only отчёт диагностики M1 (docs/architecture/marketplace-audit/09-m1-diagnostics.md):
    # читает var/log/performance-*.jsonl с потолком байт/событий и снимает состояние очередей
    # O(1)-командами Redis и агрегатным SELECT по failed. Ничего не пишет и во внешний API не
    # ходит — рутинная проверка без отдельного одобрения. --log-dir намеренно запрещён: отчёт
    # читает только каталог логов приложения. Числа ограничены по форме, период (≤ 31 дня) и
    # формат дат проверяет сама команда.
    for arg in "$@"; do
      case "$arg" in
        --no-interaction|-n|--quiet|-q|--skip-queues|--format=md|--format=json) ;;
        --from=[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]|--to=[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]) ;;
        --max-mb=[1-9]|--max-mb=[1-9][0-9]|--max-mb=[1-9][0-9][0-9]) ;;
        --max-events=[1-9]|--max-events=[1-9][0-9]*) [[ "$arg" =~ ^--max-events=[1-9][0-9]{0,6}$ ]] || { echo "Argument not allowed for $cmd: $arg" >&2; exit 2; } ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    ;;
  app:marketplace:cost-pl-mapping:apply-default)
    # Базовый маппинг затрат в ОПиУ для одной компании — то же, что кнопка UI.
    # Без --execute read-only предпросмотр; с --execute пишет
    # marketplace_cost_pl_mappings (только пустые правила, ручные не трогает),
    # поэтому запуск с --execute — отдельное одобрение Владельца (AGENTS.md §3.3).
    # Форма --company-id и --marketplace проверяется здесь, наличие — самой
    # командой (без них exit 2).
    for arg in "$@"; do
      case "$arg" in
        --no-interaction|-n|--quiet|-q|--execute) ;;
        --marketplace=ozon|--marketplace=wildberries) ;;
        --company-id=[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]) ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    ;;
  app:marketplace:sale-mapping:apply-default)
    # Базовый маппинг продаж и возвратов в ОПиУ — то же, что кнопка «Настроить
    # автоматически» на вкладке «Маппинг ОПиУ». Одна компания (--company-id) или
    # все активные SELLER-подключения (--all). Без --execute read-only
    # предпросмотр; с --execute пишет marketplace_sale_mappings (только
    # недостающие правила, существующие не трогает), поэтому запуск с --execute —
    # отдельное одобрение Владельца (AGENTS.md §3.3). Сочетание опций проверяет
    # сама команда (exit 2).
    for arg in "$@"; do
      case "$arg" in
        --no-interaction|-n|--quiet|-q|--execute|--all) ;;
        --marketplace=ozon|--marketplace=wildberries) ;;
        --company-id=[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f]-[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]) ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    ;;
  app:marketplace:month-preliminary-rebuild)
    # Только ручной режим: один этап одной компании за указанный месяц — то же
    # предварительное закрытие, что делает ночной cron за текущий месяц.
    # Без --execute read-only предпросмотр (preflight); с --execute переоткрывает
    # предварительно закрытый этап и закрывает заново, создаёт документ ОПиУ —
    # отдельное одобрение Владельца (AGENTS.md §3.3). Финальное закрытие команда
    # не трогает. Запуск без опций (все компании, текущий месяц) — дело cron,
    # здесь он запрещён: все четыре опции обязательны.
    seen_company=0; seen_marketplace=0; seen_month=0; seen_stage=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^--company-id=[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then seen_company=1
      elif [[ "$arg" =~ ^--marketplace=(ozon|wildberries)$ ]]; then seen_marketplace=1
      elif [[ "$arg" =~ ^--month=20[0-9]{2}-(0[1-9]|1[0-2])$ ]]; then seen_month=1
      elif [[ "$arg" =~ ^--stage=(sales_returns|costs)$ ]]; then seen_stage=1
      elif [[ "$arg" =~ ^(--execute|--no-interaction|-n|--quiet|-q)$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ] || [ "$seen_marketplace" -ne 1 ] || [ "$seen_month" -ne 1 ] || [ "$seen_stage" -ne 1 ]; then
      echo "Usage for $cmd: --company-id=<uuid> --marketplace=ozon|wildberries --month=YYYY-MM --stage=sales_returns|costs [--execute]" >&2
      exit 2
    fi
    ;;
  app:finance:repair-pl-tree-19621cff)
    # Одноразовый ремонт дерева ОПиУ компании 19621cff (29.10.2026): правила
    # продаж и затрат, проценты кредитов, статья ДДС, перенос операций из старых
    # статей с пересчётом регистра, структура дерева. Без --execute — предпросмотр
    # с откатом транзакции; с --execute пишет pl_categories, document_operations,
    # pl_daily_totals, правила маркетплейса, finance_loan, cashflow_categories —
    # отдельное одобрение Владельца (AGENTS.md §3.3). Удалить блок вместе с командой.
    for arg in "$@"; do
      case "$arg" in
        --no-interaction|-n|--quiet|-q|--execute) ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    ;;
  app:finance:pl-tree:apply-default)
    # Базовый шаблон дерева ОПиУ (config/finance/default_pl_tree.json) для одной
    # компании — то же, что экран /pl-categories/import?source=template.
    # Без --execute read-only план; с --execute пишет pl_categories (только
    # недостающие узлы, существующие не трогает), поэтому запуск с --execute —
    # отдельное одобрение Владельца (AGENTS.md §3.3). Компания — ровно один
    # позиционный UUID: без него команда сама вернёт ошибку, обхода всех
    # компаний нет.
    seen_company=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then seen_company=$((seen_company + 1))
      elif [[ "$arg" =~ ^(--execute|--no-interaction|-n|--quiet|-q)$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ]; then
      echo "Usage for $cmd: <companyId> [--execute]" >&2
      exit 2
    fi
    ;;
  app:marketplace:reprocess)
    # Мутирующая: переобрабатывает raw-документы WB за период тем же
    # ReprocessMarketplacePeriodAction, что и кнопка UI — sales, returns и
    # costs пересоздаются, строки, уже связанные с ОПиУ, сохраняются.
    # Запуск без --dry-run — отдельное одобрение Владельца (AGENTS.md §3.3).
    #
    # Только wildberries и ровно четыре позиционных аргумента по порядку:
    # companyId, marketplace, periodFrom, periodTo. Так нельзя пропустить
    # компанию или запустить весь объём без границ. Ozon осознанно вне списка:
    # его realization-путь пишет иначе и не проверялся для этого wrapper'а.
    # Опции: --only=all|sales_report, --dry-run.
    pos=0
    for arg in "$@"; do
      case "$pos" in
        0) [[ "$arg" =~ ^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]] && { pos=1; continue; } ;;
        1) [[ "$arg" =~ ^(wildberries|ozon)$ ]] && { pos=2; continue; } ;;
        2) [[ "$arg" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] && { pos=3; continue; } ;;
        3) [[ "$arg" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] && { pos=4; continue; } ;;
      esac
      case "$arg" in
        --no-interaction|-n|--quiet|-q|--dry-run|--only=all|--only=sales_report|--only=realization) ;;
        *) echo "Argument not allowed for $cmd: $arg" >&2; exit 2 ;;
      esac
    done
    if [ "$pos" -ne 4 ]; then
      echo "Usage for $cmd: <companyId> wildberries <periodFrom> <periodTo> [--only=all|sales_report] [--dry-run]" >&2
      exit 2
    fi
    ;;
  app:marketplace:ozon-reconciliation:run)
    # Сверка с Ozon за месяц одной компании (вкладка «Сверка Ozon»). Мутирует
    # только таблицы снимков marketplace_ozon_reconciliation_*: учёт и сырые
    # данные не меняются, во внешний API команда не ходит. На проде это всё равно
    # запись, поэтому запуск — по явной просьбе Владельца (AGENTS.md §3.3).
    #
    # Оба параметра обязательны и проверяются здесь: компания (UUID) и месяц
    # (YYYY-MM). Без компании команда не запустится, обхода всех компаний нет —
    # его делает ночной cron через :check, который сюда намеренно не добавлен.
    seen_company=0; seen_month=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^--company-id=[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then seen_company=1
      elif [[ "$arg" =~ ^--month=20[0-9]{2}-(0[1-9]|1[0-2])$ ]]; then seen_month=1
      elif [[ "$arg" =~ ^(--no-interaction|-n|--quiet|-q)$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ] || [ "$seen_month" -ne 1 ]; then
      echo "Usage for $cmd: --company-id=<uuid> --month=YYYY-MM" >&2
      exit 2
    fi
    ;;
  messenger:failed:remove)
    # Мутирующая команда: удаляет сообщение из failed-очереди безвозвратно.
    # Поэтому первым аргументом допускается только числовой id. Это заодно
    # отсекает --all, который вынес бы всю очередь целиком.
    case "${1:-}" in
      ''|*[!0-9]*) echo "First argument must be a numeric message id for $cmd" >&2; exit 2 ;;
    esac
    case "$#" in
      1) ;;
      2) if [ "${2}" != "--force" ]; then echo "Only --force is allowed for $cmd: ${2}" >&2; exit 2; fi ;;
      *) echo "Too many arguments for $cmd" >&2; exit 2 ;;
    esac
    ;;
  app:ingestion:ozon-accrual:normalize-stored)
    # Мутирующая: перестраивает канонические транзакции из уже сохранённого
    # сырья текущим маппером. Нужна там, где повторная выборка бессильна —
    # дедуп сырья идёт по external_id и хешу содержимого, поэтому исторические
    # окна, по которым Ozon отдаёт те же данные, переиспользуются без
    # перенормализации. Разбор — docs/tasks/ozon-accrual-retype-boundary/.
    #
    # Диапазон дат обязателен: без него команда взяла бы неопределённый объём.
    # --dispatch намеренно не разрешён: ремонт требует --include-done, а тот
    # осмыслен только вместе с --execute-inline (иначе намерение replay теряется
    # в очереди, команда это и сама отвергает).
    seen_company=0; seen_from=0; seen_to=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^--company-id=[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then seen_company=1
      elif [[ "$arg" =~ ^--from=[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then seen_from=1
      elif [[ "$arg" =~ ^--to=[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then seen_to=1
      elif [[ "$arg" =~ ^--shop-ref=[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then :
      elif [[ "$arg" =~ ^--limit=[1-9][0-9]{0,2}$ ]]; then :
      elif [ "$arg" = "--include-done" ]; then :
      elif [ "$arg" = "--dry-run" ]; then :
      elif [ "$arg" = "--execute-inline" ]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ] || [ "$seen_from" -ne 1 ] || [ "$seen_to" -ne 1 ]; then
      echo "--company-id=<uuid>, --from=YYYY-MM-DD and --to=YYYY-MM-DD are required for $cmd" >&2; exit 2
    fi
    ;;
  app:inventory:renormalize-snapshots)
    # Мутирующая команда: пере-нормализует исторические снапшоты остатков.
    # Разрешены только перечисленные флаги строгой формы; --execute допускается
    # лишь вместе с обязательным диапазоном дат, чтобы случайный запуск не мог
    # затронуть неопределённый объём данных. Семантику диапазона (конец строго
    # раньше сегодняшнего дня) проверяет сама команда — wrapper держит форму.
    seen_from=0; seen_to=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^--from=[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then seen_from=1
      elif [[ "$arg" =~ ^--to=[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then seen_to=1
      elif [[ "$arg" =~ ^--source=(ozon|wildberries)$ ]]; then :
      elif [[ "$arg" =~ ^--company=[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then :
      elif [ "$arg" = "--execute" ]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_from" -ne 1 ] || [ "$seen_to" -ne 1 ]; then
      echo "Both --from=YYYY-MM-DD and --to=YYYY-MM-DD are required for $cmd" >&2; exit 2
    fi
    ;;
  app:inventory:unmapped-stock-check)
    # Read-only гейт расхождений «остаток есть, карточки в каталоге нет».
    # Аргументы запрещены: --window-days нужен только для ручного разбора, а для
    # регулярного прогона строгий запрет проще и надёжнее проверки формы.
    if [ "$#" -ne 0 ]; then echo "Arguments not allowed for $cmd" >&2; exit 2; fi
    ;;
  app:messenger:failed-queue-check)
    # Read-only гейт очереди failed: только глубина и возраст (SELECT по messenger_messages).
    # Ничего не retry/remove/ack, внешних вызовов нет. Аргументы запрещены.
    # Ненулевой exit code — штатный результат гейта (ERROR), а не ошибка wrapper'а.
    if [ "$#" -ne 0 ]; then echo "Arguments not allowed for $cmd" >&2; exit 2; fi
    ;;
  app:source-facts:health-check)
    # Read-only гейт канала фактов (MarketplaceRawFacts): пачки в карантине и потоки без
    # применённых пачек дольше STALE_HOURS (SELECT по sf_*). Ничего не пишет, к сервисам не ходит.
    # Аргументы запрещены. Ненулевой exit code — штатный результат гейта; проблемы уходят
    # logger->error → GlitchTip, поэтому ручной прогон при карантине обновляет issue (cron 09:10).
    if [ "$#" -ne 0 ]; then echo "Arguments not allowed for $cmd" >&2; exit 2; fi
    ;;
  app:directories:integrity-check)
    # Read-only гейт справочников: соседние статьи ОПиУ, ДДС и Баланса с одинаковым названием
    # (SELECT ... GROUP BY). Ничего не пишет, внешних вызовов нет. Аргументы запрещены.
    # Ненулевой exit code — штатный результат гейта (ERROR), а не ошибка wrapper'а.
    if [ "$#" -ne 0 ]; then echo "Arguments not allowed for $cmd" >&2; exit 2; fi
    ;;
  app:finance:verify-pl-register)
    # Read-only сверка регистра ОПиУ (pl_daily_totals) с документами: пересчёт в памяти и
    # SELECT, ничего не пишет, внешних вызовов нет (docs/tasks/cash-pl-idempotency, этап 1).
    # Ненулевой exit code — найдено расхождение, а не ошибка wrapper'а.
    for arg in "$@"; do
      if   [[ "$arg" =~ ^--company=[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then :
      elif [[ "$arg" =~ ^--(from|to)=[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    ;;
  app:counterparty:refresh-display-names)
    # Только сухой прогон: отчёт «сырое → отображаемое» по правилам названий контрагентов
    # (docs/plan/counterparty-display-name.md, этап 3). --dry-run обязателен — без него команда
    # пишет display_name; запись на проде — отдельное согласие Владельца, через wrapper её нет.
    # Разрешение Владельца 14.10.2026. Вывод содержит названия и ФИО ИП — только для отчёта.
    seen_dry_run=0
    for arg in "$@"; do
      if   [ "$arg" = "--dry-run" ]; then seen_dry_run=1
      elif [[ "$arg" =~ ^--samples=[0-9]{1,4}$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_dry_run" -ne 1 ]; then echo "--dry-run is required for $cmd" >&2; exit 2; fi
    ;;
  app:cash:close-lost-import-jobs|app:cash:recalculate-allocated-amounts)
    # Только dry-run ремонта ДДС (docs/tasks/cash-pl-idempotency, этап 4): SELECT кандидатов по
    # компании, ничего не пишет, внешних вызовов нет. --execute через wrapper не пропускается —
    # запись на проде запускает Владелец. --company обязателен.
    seen_company=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^--company=[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$ ]]; then seen_company=1
      elif [ "$cmd" = "app:cash:close-lost-import-jobs" ] && [[ "$arg" =~ ^--older-than-hours=[0-9]{1,5}$ ]]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ]; then echo "--company is required for $cmd" >&2; exit 2; fi
    ;;
  app:cash:cashflow-core:apply)
    # Базовое дерево ДДС (core.yaml) для одной существующей компании
    # (docs/tasks/cashflow-group-chart/stages/stage-0a-core-for-existing.md). Без --execute —
    # read-only план; с --execute удаляет только несистемные статьи без ссылок и создаёт
    # ядро; если статья используется, команда отказывает. Запуск с --execute — одобрение Владельца.
    # UUID компании позиционный и обязателен.
    seen_company=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] && [ "$seen_company" -eq 0 ]; then seen_company=1
      elif [ "$arg" = "--execute" ] || [ "$arg" = "--no-interaction" ] || [ "$arg" = "-n" ]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ]; then echo "companyId is required for $cmd" >&2; exit 2; fi
    ;;
  app:cash:ai-suggestions:reopen-no-answer)
    # Переоткрыть ИИ-подсказки «нет ответа» компании после смены дерева ДДС
    # (docs/tasks/ai-no-answer-reopen/TASK.md). Без --execute — только счёт; с --execute
    # подсказки становятся stale и операции попадают в часовой app:cash:ai-categorize (платно, копейки).
    # Запуск с --execute — одобрение Владельца. UUID компании позиционный и обязателен.
    seen_company=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] && [ "$seen_company" -eq 0 ]; then seen_company=1
      elif [ "$arg" = "--execute" ] || [ "$arg" = "--no-interaction" ] || [ "$arg" = "-n" ]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ]; then echo "companyId is required for $cmd" >&2; exit 2; fi
    ;;
  app:cash:group-chart:sync)
    # Синхронизация дерева ДДС компании с эталоном группы
    # (docs/tasks/cashflow-group-chart/stages/stage-2.md). Без --execute — read-only план;
    # с --execute привязывает статьи по коду и названию и создаёт недостающие, ничего не удаляет.
    # Запуск с --execute — одобрение Владельца. UUID компании позиционный и обязателен.
    seen_company=0
    for arg in "$@"; do
      if   [[ "$arg" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] && [ "$seen_company" -eq 0 ]; then seen_company=1
      elif [ "$arg" = "--execute" ] || [ "$arg" = "--no-interaction" ] || [ "$arg" = "-n" ]; then :
      else echo "Argument not allowed for $cmd: $arg" >&2; exit 2
      fi
    done
    if [ "$seen_company" -ne 1 ]; then echo "companyId is required for $cmd" >&2; exit 2; fi
    ;;
  *) echo "Command not allowed: $cmd" >&2; exit 2 ;;
esac

# ─── восстановление окружения из работающих контейнеров ────────────────────

declare -A SRC

load_env() {
    local container="$1" k v
    if [ "$(docker inspect "$container" --format '{{.State.Running}}' 2>/dev/null)" != "true" ]; then
        echo "codex-console: контейнер $container не запущен" >&2
        exit 3
    fi
    unset SRC; declare -gA SRC
    # Ключи фильтруются по форме имени: строка-продолжение многострочного
    # значения под неё не подходит и отдельной переменной не становится.
    while IFS='=' read -r k v; do
        if [[ "$k" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
            SRC["$k"]="$v"
        fi
    done < <(docker inspect "$container" --format '{{range .Config.Env}}{{println .}}{{end}}')
}

require() {   # require <имя-в-compose> <имя-в-контейнере> <контейнер>
    local dst="$1" src="$2" from="$3"
    if [ -z "${SRC[$src]+x}" ]; then
        echo "codex-console: переменная $src не найдена в $from" >&2
        exit 3
    fi
    export "$dst=${SRC[$src]}"
}

load_env "$ENV_SOURCE_PHP"
for v in "${PHP_ENV_VARS[@]}"; do
    if [ -n "${SRC[$v]+x}" ]; then export "$v=${SRC[$v]}"; fi
done
# В compose переменная зовётся SITE_MAILER_DSN, внутри контейнера — MAILER_DSN.
require SITE_MAILER_DSN MAILER_DSN "$ENV_SOURCE_PHP"

# POSTGRES_PASSWORD в php-контейнеры не пробрасывается: он подставляется внутрь
# DATABASE_URL ещё при разборе compose. Единственный контейнер, несущий его
# отдельной переменной, — сам postgres.
load_env "$ENV_SOURCE_PG"
require POSTGRES_PASSWORD POSTGRES_PASSWORD "$ENV_SOURCE_PG"
if [ -z "$POSTGRES_PASSWORD" ]; then
    echo "codex-console: POSTGRES_PASSWORD пуст — окружение прочитано неверно" >&2
    exit 3
fi

# Каталог проекта и файл compose берём из меток самого контейнера, чтобы путь
# деплоя не дублировался здесь константой и не разошёлся с ним молча.
project_dir="$(docker inspect "$ENV_SOURCE_PHP" \
    --format '{{index .Config.Labels "com.docker.compose.project.working_dir"}}')"
config_file="$(docker inspect "$ENV_SOURCE_PHP" \
    --format '{{index .Config.Labels "com.docker.compose.project.config_files"}}')"
if [ -z "$project_dir" ] || [ -z "$config_file" ]; then
    echo "codex-console: не удалось определить каталог compose-проекта" >&2
    exit 3
fi
cd "$project_dir"

# Метка перечисляет файлы через запятую: с #3042 деплой поднимает контейнеры с
# `-f docker-compose.prod.yml -f compose.digest.json` (digest закрепляет образ релиза).
# Каждый файл — отдельный -f, иначе compose ищет один файл с запятой в имени.
compose_files=()
IFS=',' read -ra config_files <<< "$config_file"
for f in "${config_files[@]}"; do
    compose_files+=(-f "$f")
done

# memory_limit не переопределяем. Тяжёлую работу делают подпроцессы, которые
# стартуют как новый php и читают php.ini (1024M) — родительский `php -d` на них
# не распространяется, поэтому прежний `-d memory_limit=512M` ограничивал только
# оркестратор. Потолок задаёт cgroup контейнера: 1536M.
exec docker compose "${compose_files[@]}" run --rm --no-deps -T "$RUN_SERVICE" \
    bin/console "$cmd" "$@"
