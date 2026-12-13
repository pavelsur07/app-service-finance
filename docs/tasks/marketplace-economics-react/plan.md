# marketplace-economics-react: «Экономика SKU» на React-острове

Задача Владельца (13.12.2026): перевести `/marketplace/economics` на React по аналогии с
`/marketplace-analytics/unit-extended`, добавить сортировку кликом по шапке, определить общие
React-компоненты.

Страница «По SKU» переходит с серверного Twig на остров: фильтры, сортировка и пагинация без
перезагрузки. «Динамика», «ОПиУ», «Качество данных» остаются на Twig.

Решения исполнителя (Владелец может поправить):

1. От `unit-extended` — схема (Twig-рамка → entry → Widget + хук + api → JSON API) и сортировка
   кликом по шапке с шевроном. Фильтры, деньги, пагинация, состояние в адресе — как у острова
   «Операции ДДС» (`modules/cash/features/transactions-list`, 12.12.2026).
2. Сортировка — на сервере: у отчёта пагинация (50 строк), xlsx идёт в том же порядке, `sort`/`dir`
   остаются в адресе. В `unit-extended` сортирует браузер, потому что загружены все строки.
3. Имена GET-параметров страницы прежние: `from`, `to`, `q`, `channel`, `connection`, `category[]`,
   `tags[]`, `tags_mode`, `group`, `alloc`, `sort`, `dir`, `page`, `limit`.
4. Формулы — только на сервере (`SkuMetrics`): в JSON готовые суммы и проценты.
5. CSS — текущие классы страницы (`.me-*`, `.vf-*`, Tabler); новых стилей таблицы нет.
6. Закреплённая шапка и нижняя прокрутка — существующий код `assets/pages/marketplace_economics.js`,
   вынесенный в модуль; `useFixedHeader` из `unit-extended` не используется (одноуровневая шапка).
7. Решение 12.12.2026 (#3219, «остров ради фильтров не делаем») этой задачей отменяется для «По SKU».
   `_filters.html.twig` остаётся «Динамике».

Вне задачи: вкладка «Динамика», перевод `unit-extended` и «Операций ДДС» на новые общие компоненты,
новые npm-пакеты, изменение формул и состава колонок.

Baseline (13.12.2026, `master` 23b8c5035): `php bin/phpunit tests/Functional/MarketplaceEconomics`
— OK, 25 тестов, 355 проверок.

## Stage 1: JSON API отчёта и сортировка по любой колонке
Risk: HIGH-LOCAL (новый эндпоинт)
stage_base_commit: 23b8c5035
Definition of Done:
- `GET /api/marketplace-economics/sku` отдаёт отчёт R1: строки страницы, группы, «Нераспределено»,
  «Итого», справку (кабинеты, каналы, дни, дни без себестоимости, доля выручки с категорией), пагинацию.
- `GET /api/marketplace-economics/sku/export` — xlsx по тем же параметрам; оба читают один Request DTO.
- `sort` — любая колонка отчёта; затраты — по величине расхода; пустые значения в конце;
  прежние значения `sort` работают как раньше.
- Неверный ввод — 422 `{error: {code, message, fields?}}`.
- Тесты: числа API совпадают с HTML-страницей на тех же фикстурах; сортировка по новым колонкам,
  пустые значения, группы; изоляция компаний; 422; xlsx по новому адресу.
- `ARCHITECTURE.md` — эндпоинты и сортировка; OpenAPI, `schema.d.ts`.
- Исключено: изменения HTML-страницы и фронта.
Work items:
- 1.1 — сортировка по любой колонке в `SkuEconomicsReportBuilder` (красный тест → код; выполнен после 1.2 — тест на API)
- 1.2 — Request / Response DTO, контроллеры API и экспорта, слушатель ошибок
- 1.3 — тесты API рядом с проверками HTML, OpenAPI, `ARCHITECTURE.md`
Stage checks:
- `php bin/phpunit tests/Functional/MarketplaceEconomics tests/Unit/MarketplaceEconomics`
- PHPStan по каталогам `src/MarketplaceEconomics`, `tests/Functional/MarketplaceEconomics`; cs-check изменённых файлов
Reviewer focus:
- компания берётся из сессии до чтения данных; паритет чисел API и HTML; знак сортировки затрат;
  один разбор параметров у таблицы и xlsx

## Stage 2: общие компоненты фронта
Risk: MEDIUM (вынос кода, которым пользуются пять Twig-страниц)
Definition of Done:
- `assets/sticky_table.js` — закреплённая шапка и нижняя прокрутка с `destroy()`; Twig-страницы
  («Динамика», «Качество», «ОПиУ», «Воронка», «План-Факт») работают через него без изменений поведения.
- `shared/ui/SortLink` — заголовок-ссылка с шевроном и `aria-sort`.
- `shared/filters/CheckListPicker` — окно пилюли с флажками, «Применить» и «Сбросить».
- `shared/lib/useUrlState` — состояние в адресе: `pushState`, «Назад» / «Вперёд».
- vitest на чистую логику; `npm run lint`, `build`, `test:unit`.
- Исключено: правки `unit-extended` и острова «Операции ДДС».
Reviewer focus:
- поведение Twig-страниц после выноса; утечки слушателей при `destroy()`

## Stage 3: остров «Экономика SKU»
Risk: MEDIUM
Definition of Done:
- `modules/marketplace-economics/features/sku-economics/`: Widget (smart) + View (dumb), строка
  фильтров, таблица с двухуровневой шапкой, настройка колонок (ключ `localStorage` прежний),
  пояснения, пустые состояния, ошибка, пагинация; entry `marketplace_economics_sku_page`.
- Состояние в адресе; ответ устаревшего запроса отбрасывается.
- vitest: адрес ↔ состояние, чипсы «Применено», видимость колонок и групп шапки, следующая сортировка.
- `npm run lint`, `build`, `test:unit`, `api:types:check`.
- Исключено: переключение страницы (Stage 4).
Reviewer focus:
- всё видимое на Twig-странице есть в острове; `any`/`!` нет; запросы только через `apiFetch`

## Stage 4: переключение страницы
Risk: MEDIUM
Definition of Done:
- `sku.html.twig` — рамка с островом; `SkuEconomicsController` не разбирает фильтры; удалены
  Twig-таблица и ванильный выбор колонок; `?format=xlsx` на HTML-маршруте — редирект на экспорт API.
- HTML-проверки тестов заменены проверками API и тестом рамки; число проверяемых чисел не уменьшилось.
- `ARCHITECTURE.md`, `CLAUDE.frontend.md` (таблица «факт»), `docs/architecture/changelog.md`.
- Стенд: скриншоты страницы — фильтры, сортировка, группы, пустое состояние, узкий экран.
- Полные гейты, внутреннее ревью в свежей сессии, внешнее ревью, PR Ready.
Reviewer focus:
- старые ссылки и закладки (включая скаляр `?category=`) открывают тот же отчёт; вкладки несут фильтры
