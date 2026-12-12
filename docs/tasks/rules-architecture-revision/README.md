# Ревизия правил и архитектурных документов (2026-12-12)

## Задача

Провести ревизию и оптимизировать `AGENTS.md`, `CLAUDE.md`, `ARCHITECTURE.md`,
`CLAUDE.frontend.md` и остальные файлы, которые описывают архитектуру и правила
проекта. Код не менялся: только документы.

## Результат

- `ARCHITECTURE.md` собран по модулям: сначала сквозные разделы, затем один
  раздел `## Модуль <Имя>` на модуль. Журнал изменений (369 строк) вынесен в
  `docs/architecture/changelog.md`. Файл стал меньше на 120 КБ, раздел модуля
  читается одним куском.
- `AGENTS.md` подключён в `CLAUDE.md` строкой `@AGENTS.md`: Claude Code теперь
  получает оба файла всегда, блок «Стиль» живёт в одном месте.
- Правила и примеры сверены с кодом; устаревшее и противоречия исправлены в
  трёх десятках файлов.

## Что выполнено

| Файл | Что изменилось |
|---|---|
| `ARCHITECTURE.md` | Пересборка по модулям; добавлены модули `Api`, `Settlement`, значения Enum, шесть cron-команд, назначения Redis, пять методов Facade, полный список тегов; убраны законченный план переноса легаси и устаревший перечень OpenAPI |
| `AGENTS.md` | Карта документов: `site/src/CLAUDE.md`, `changelog.md`, `local-acceptance.md`, `apps/README.md`, `gateway/README.md`; блок «Стиль» согласован с §4–§8; `make help` (цели нет) |
| `CLAUDE.md` | Импорт `@AGENTS.md`; «Legacy-зона» по факту (корневые каталоги пусты, легаси-модули по ADR 13.11); модификаторы классов согласованы с кодом и `PATTERNS.md` |
| `CLAUDE.frontend.md` | Факты на 12.12; клиентского shell'а на ките нет — кит только в админке; два раздела про `apps/` слиты в один без повтора `apps/README.md`; ДС v3.5 |
| `PATTERNS.md` | 54 правки: примеры, противоречившие правилам (try/catch в JSON-контроллере, `error` + rethrow в Handler, Facade без `companyId`, оптимистичная блокировка без `lock()`, `MapQueryString` без 422), эталоны на существующие классы, ссылки на `site/src/CLAUDE.md` |
| `site/src/CLAUDE.md` | Несуществующий `AppException` → `\DomainException` |
| `docs/workflow/*` | Гейты и ревью по `AGENTS.md` §5–§7.2, выпуск миграции одним dispatch `release`, структура модуля по коду, два shell'а Twig |
| `docs/maintenance/*` | Деплой ждёт PHPStan; read-only проверки без отдельного запроса; снятые команды убраны |
| `services/**`, `docs/architecture/service-gateway.md`, `apps/README.md`, `README.md`, `screen-intake.md` | Область сервисов, каналы снимка и квоты, статусы «в проде», мёртвые ссылки и команды |

Номера разделов `PATTERNS.md`, § в `AGENTS.md` и названия разделов, на которые
ссылаются сообщения PHPStan-правил («Транзакции», «Формы», «IDOR»), не менялись.

## Изменения смысла правил

1. `AGENTS.md` загружается в Claude Code всегда (импорт), +24 КБ постоянного
   контекста. Раньше — только если агент открыл файл сам.
2. Блок «Стиль»: «план и чек-лист до начала» и «один коммит — одна задача»
   уточнены по §4–§5 и §8 (план в чате для Fast Path/XS/Small, коммит на Stage
   в Large).
3. История изменений контрактов пишется в `docs/architecture/changelog.md`, а не
   в `ARCHITECTURE.md`.
4. `ARCHITECTURE.md`: вместо «нет нужного метода — спроси» действует правило
   `CLAUDE.md` «Перед кодом» — создать в scope и описать.
5. Модификаторы: Action, Facade, Query без изменяемого состояния —
   `final readonly class` (так написано больше половины существующих классов:
   Facade 30 из 41, Query 109 из 158, Action 161 из 296).
6. «Legacy-зона» называет легаси-модули `Marketplace`, `MarketplaceAds`,
   `Ingestion` по ADR от 13.11.2026.
7. `PATTERNS.md` §23: ветка «`error` и `return` без `Unrecoverable`», когда
   отказ уже записан (эталон — `SyncWbFinancialReportDayHandler`, #3188).
8. Параметр размера страницы в примере §25 — `limit`, как в
   `site/src/CLAUDE.md`.

## Чек-лист приёмки

- [x] Ни одна строка содержания `ARCHITECTURE.md` не потеряна: `verify.py`
      печатает `lost: 0`; вне переноса — только 13 служебных строк
- [x] Все 369 строк журнала перенесены
- [x] Заголовки `PATTERNS.md` и `AGENTS.md` совпадают с прежними
- [x] Пути в правилах существуют (кроме помеченных «нет» и иллюстративных)
- [x] Блоки кода закрыты во всех изменённых файлах
- [x] Тесты и workflow содержимое этих документов не разбирают

Повторить сверку пересборки:

```bash
git show ce79ac60d:ARCHITECTURE.md > /tmp/arch_old.md
git show dbe19b338:ARCHITECTURE.md > /tmp/arch_new.md
git show dbe19b338:docs/architecture/changelog.md > /tmp/changelog.md
python3 docs/tasks/rules-architecture-revision/verify.py /tmp/arch_old.md /tmp/arch_new.md /tmp/changelog.md /dev/null
```

## Не сделано, на решение Владельца

- Разнести `ARCHITECTURE.md` по файлам модулей (`docs/architecture/modules/`):
  файл остаётся 875 КБ, но читается по разделам.
- История этапов внутри разделов (`Stage 7.5 adds…` в Cash и Finance) — перенести
  в журнал.
- Не описаны в `ARCHITECTURE.md`: `FinanceFacade::getSettlementSourceCashIds`,
  `CompanyFacade::lockFinancialMaintenance`, `ProductFacade`,
  `ProductPurchasePriceFacade::getPurchasePriceAt`,
  `MarketplaceListingLinkingFacade`; разделы Enum покрывают 30 из 160.
- Корневой `screen-intake.md` (анализ макета) устарел и ни разу не дал отчёта;
  рядом живёт `site/screens/screen-intake.md` с тем же именем. Добавлена только
  пометка о путях и STOP.
- `docs/maintenance/prod-access.md` описывает примерно половину команд wrapper'а;
  блок `repair-pl-tree-19621cff` в `codex-console.sh` остался (команды в коде
  нет) — правка скрипта меняет его md5 и требует переустановки на проде.
- `docs/workflow/health-gates.md`: каталог 17 гейтов занимает 85 % файла —
  свернуть в таблицу.
- `gateway/README.md` и `deploy-gateway.yml` содержат IP хоста шлюза вопреки
  `AGENTS.md` §9.
- `Makefile`: цели `sched-*` обращаются к сервису `scheduler`, которого нет в
  локальном compose.
- Дубли текста правил между `PATTERNS.md` и `CLAUDE.md` оставлены: `PATTERNS.md`
  читается по разделам, разошедшиеся места выровнены.
