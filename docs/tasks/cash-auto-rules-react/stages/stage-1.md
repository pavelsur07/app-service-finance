# Stage 1: API чтения раздела «Автоправила ДДС»

stage_base_commit: см. checkpoint.md (коммит Phase 0).

## Задача
Дать React-островам раздела JSON со всеми данными, которые сейчас готовят HTML-контроллеры
страниц: список, проверка правила, качество версии, качество компании и операции покрытия,
кандидаты, продавцы в выписках. HTML-страницы в этом этапе не меняются.

## Результат
Эндпоинты `GET /api/cash/auto-rules…` (имена маршрутов `api_cash_auto_rule_*`), Request/Response
DTO с OpenAPI, функциональные тесты. Общая логика вынесена из HTML-контроллеров в сервисы/Query,
которыми пользуются и HTML-контроллеры (до Stage 5), и API — без дублирования.

## Контракт (принципы)
- Пути: `/api/cash/auto-rules` (список), `/api/cash/auto-rules/{id}/check`,
  `/api/cash/auto-rules/{id}/quality/{revision}/{metric}`, `/api/cash/auto-rules/quality`,
  `/api/cash/auto-rules/quality/operations/{metric}`, `/api/cash/auto-rules/candidates`,
  `/api/cash/auto-rules/merchant-aliases`. `{id}` — `Requirement::UUID`.
- Параметры query — те же имена, что у страниц (inventory.md §1–9): остров передаёт в API
  `window.location.search` как есть.
- Права 1:1 со страницами (inventory.md §0): список и проверка — `ROLE_USER`; остальное —
  `FINANCE_READ`.
- Ошибки — исключения → `CashExceptionListener` → `{error:{code,message,fields?}}`: неверный
  период/фильтр — 422 с текстом прежнего сообщения; нет/чужое — 404 (тексты прежние, где были).
- JSON snake_case. Даты `Y-m-d`, суммы — строки как в БД + `currency`, форматирует фронт.
- Всё, что в Twig вычислялось логикой (строка условий правила, «нет совпадений», проблема статьи,
  повтор условий, метка ЦФО с запасным текстом, статус строки проверки и тексты плана, проценты
  точности/покрытия, статусы поисков фраз, флаги видимости блоков) — готовыми строками/флагами.
- Сериализация результата предпросмотра (`CashTransactionAutoRulePreviewResult`: impact с
  исходами и примерами ≤5, таблица полей, diagnostics) — один общий Response-класс: им же
  воспользуются форма правила и продавцы в Stage 2.

## Что считаем выполненным
- Все 7 эндпоинтов отвечают данными, достаточными для экрана из inventory.md без других
  запросов (кроме справочников страницы: статьи, счета — их отдаст оболочка в Stage 5).
- Число SQL-запросов списка не растёт с числом строк (тест).
- Тесты: данные, фильтры и поиск списка, изоляция компаний (404/пусто), коды ошибок 422/404,
  права (403 без FINANCE_READ там, где он нужен), формат ошибок.
- PHPStan по src/Cash и tests/Functional/Cash — без новых ошибок; CS — чисто.

## Итог (18.12.2026)
7 GET-эндпоинтов `api_cash_auto_rule_*`, логика экранов вынесена в `src/Cash/Http/*Page|View` (ими же
пользуются HTML-контроллеры до Stage 5), общий `CashAutoRulePreviewView`. Тесты
`tests/Functional/Cash/Api/AutoRule` — OK 13/403; регресс раздела — OK 61/907; CS, PHPStan
(src/Cash, tests/Functional/Cash) — чисто; `schema.d.ts` перегенерирован.
Отступления: `{id}` — прежний regex страницы (тестовые id не v7); проверка правила в API — 422
(страница пока 400). Ревью этапа: контроллеры тонкие, компания везде из ActiveCompanyService,
права 1:1; BLOCKER/IMPORTANT нет.

## Чек-лист приёмки
- [ ] список: фильтры category/includeChildren/action/operationType/status/q/page/from/to, 50 на стр.,
      порядок createdAt, метрики по всем ревизиям, has_any_rule, observed_since
- [ ] check: 422 на неверные dateFrom/dateTo/limit, отключённое правило проверяется как включённое
- [ ] quality: 404 на revision > текущей, метрики-вкладки со счётчиками, точность/доля исправлений,
      can_search_exclusion
- [ ] company quality + coverage operations: 422 «Укажите валюту и направление из отчёта.»
- [ ] candidates: 404 на неверные search/rule, все 4 блока, отклонённые отфильтрованы
- [ ] merchant-aliases: 25 на стр., ?transaction → merchant, 404 на чужую операцию
- [ ] тесты зелёные, PHPStan/CS чистые
