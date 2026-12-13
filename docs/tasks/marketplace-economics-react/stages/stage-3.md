### Stage 3: остров «По SKU» — DONE

**Risk:** MEDIUM
**Stage base commit:** коммит Stage 2
**Work items:** 3.1, 3.2, 3.3, 3.4

#### What was done
- `modules/marketplace-economics/features/sku-economics/`: Widget (smart) → `useSkuEconomics` → View (dumb).
- Состояние отчёта — в адресе, имена параметров прежние; читаются `category[]`, `category[0]` и старый
  скаляр `?category=`. Значения по умолчанию в адрес не пишутся.
- Таблица: двухуровневая шапка, сортировка кликом по любому заголовку (текст — с возрастания, числа и
  ABC — с убывания), группы со ссылкой на листинги, «Нераспределено» и «Итого», закреплённая шапка.
- Окно «Колонки» — тот же ключ `localStorage`, что у Twig-страницы: выбор пользователя сохраняется.
- Фильтры: пресеты периода, сегмент группировки, диапазон и поиск, пилюли, разнесение, «Применено».
- Ошибки: 422 — текст сервера и «Сбросить фильтры»; страница за концом списка — на первую; прочее — «Повторить».
- Формул на фронте нет: остров форматирует готовые значения API.

#### Files changed
- `site/assets/react/modules/marketplace-economics/features/sku-economics/*` — new (11 файлов, из них 2 теста)
- `site/assets/react/entrypoints/marketplace_economics_sku_page.tsx` — new
- `site/vite.config.js` — modified (entry `marketplace_economics_sku_page`)

#### Definition of Done
- [x] остров собирается отдельным entry, типы ответа — из `schema.d.ts`
- [x] id колонок типизированы значениями `sort` API: колонка с неизвестной серверу сортировкой не соберётся
- [x] vitest: адрес ↔ состояние, запросы API / xlsx / «Динамика», чипсы, колонки вида, группы шапки
- [ ] ручной smoke — в Stage 4, когда остров подключён к странице

#### Checks
- `npm run lint` — 0 замечаний; `npm run test:unit` — 249 тестов; `vite build` — собрано;
  `npm run api:types:check` — совпадает

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none (до smoke)
- упрощение с пометкой `ponytail:` — раскрытие длинного значения есть у каждой ячейки, а не только у обрезанной

#### External review
- required: no (раунд на handoff)

#### Next
- continue to Stage 4 automatically
