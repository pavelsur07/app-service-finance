### Stage 4: переключение страницы — DONE

**Risk:** MEDIUM
**Stage base commit:** `4b62b7b6a` (Stage 3)
**Work items:** 4.1, 4.2, 4.3

#### What was done
- `/marketplace/economics` — рамка с островом `marketplace-economics-sku`. `SkuEconomicsController` отчёт
  не строит и адрес не разбирает: отдаёт период по умолчанию (`SkuEconomicsRequest::defaultPeriod()`),
  категории и теги своей компании, названия каналов и адреса.
- `?format=xlsx` на адресе страницы — редирект на `/api/marketplace-economics/sku/export` с теми же
  параметрами (скаляр `?category=` приводится к списку): старые ссылки на файл работают.
- Удалены Twig-таблица R1 и ванильное окно «Колонки»; `pages/marketplace_economics.js` остался для
  «Динамики» (закреплённая шапка).
- Тесты: числовые проверки R1 переведены с HTML на API на тех же фикстурах; добавлены тесты рамки
  (props только своей компании, период по умолчанию, адреса). Сравнения «Динамика = R1» в
  `EconomicsDynamicsPageTest` берут R1 из API.
- Исправлен дефект, который был и на Twig-странице: в режиме «По категориям / По тегам» первая колонка
  стояла со сдвигом 240 px и наезжала на соседние. Теперь одна ячейка у края шириной в SKU + наименование.
- Документы: `ARCHITECTURE.md` (R1 — остров, окно «Колонки»), `CLAUDE.frontend.md` (таблица «факт»),
  `docs/architecture/changelog.md` 2.305.

#### Files changed
- `site/src/MarketplaceEconomics/Controller/SkuEconomicsController.php` — modified (рамка)
- `site/src/MarketplaceEconomics/Api/Request/SkuEconomicsRequest.php` — modified (`defaultPeriod()`)
- `site/templates/marketplace_economics/sku.html.twig` — modified (рамка), `_filters.html.twig` — комментарий
- `site/assets/pages/marketplace_economics.js`, `site/assets/styles/pages/marketplace-economics.css` — modified
- `site/assets/react/modules/marketplace-economics/features/sku-economics/state.test.ts` — modified (поиск «0»)
- `site/tests/Functional/MarketplaceEconomics/{SkuEconomicsPageTest,SkuEconomicsByCategoryTest,EconomicsDynamicsPageTest}.php` — modified
- `ARCHITECTURE.md`, `CLAUDE.frontend.md`, `docs/architecture/changelog.md` — modified

#### Definition of Done
- [x] рамка с островом, контроллер без разбора фильтров, Twig-таблица и ванильный выбор колонок удалены
- [x] `?format=xlsx` на HTML-маршруте — редирект на экспорт API (тест)
- [x] HTML-проверки заменены проверками API и тестом рамки
- [x] документы обновлены
- [x] стенд: вход, таблица, прокрутка с закреплённой шапкой, сортировка (в том числе по копии шапки),
  пагинация и «Назад», группы и переход в листинги группы, пилюля тегов с режимом, окно «Колонки»,
  «не разносить», 422, страница за концом списка, пустой поиск, узкий экран 390 px; соседи на общих
  частях — «Динамика» (закреплённая шапка) и «Операции ДДС» (поиск)

#### Checks
- phpunit `tests/Functional/MarketplaceEconomics tests/Unit/MarketplaceEconomics tests/Functional/MarketplaceQuality` —
  43 теста, 372 проверки, зелёные
- PHPStan `src/MarketplaceEconomics tests/Functional/MarketplaceEconomics` — 0 ошибок (поймал импорт
  `Marketplace\DTO` в контроллере — правило `phpat.testMarketplaceEconomicsReadsCanonOnly`, исправлено)
- php-cs-fixer без кеша — 0 файлов; twigcs + `lint:twig` — чисто
- `npm run lint` — 0; `npm run test:unit` — 249; `vite build` — собрано
- стенд: в консоли браузера только ожидаемые 422 (проверка ошибок); до правки колонки групп —
  `left 240 / width 240`, после — `left 0 / width 380` (390 px: `0 / 200`)

#### Internal review
- iterations: 1; BLOCKER: none; IMPORTANT: 1 — импорт DTO чужого модуля в контроллере (исправлено)
- MINOR, исправлено: сдвиг колонки групп (дефект Twig-страницы, виден и в острове)
- FOLLOW-UP: «Динамика» на React (уберёт `_filters.html.twig` с ветками, которые теперь никто не передаёт)

#### External review
- required: yes — раунд на handoff

#### Next
- handoff: полные гейты, внутреннее ревью в свежей сессии, внешнее ревью, PR
