### Stage 2: общие части фронта — DONE

**Risk:** MEDIUM
**Stage base commit:** `9d7791170`
**Work items:** 2.1, 2.2, 2.3, 2.4

#### What was done
- `assets/sticky_table.js` — закреплённая шапка и нижняя полоса прокрутки вынесены из
  `pages/marketplace_economics.js` в модуль с `destroy()`; клик по ссылке копии шапки
  срабатывает как клик по исходной (у острова на ней обработчик без перезагрузки);
  `disclose: false` — разметку ячеек не трогать. Twig-страницы работают как раньше.
- `shared/ui/SortLink` + `shared/ui/sort.ts` (`nextSort`, `ariaSort`) — заголовок колонки с сортировкой.
- `shared/filters/CheckListPicker` — окно пилюли с несколькими значениями (флажки, «Применить», «Сбросить»).
- `shared/filters/SearchBox` и `shared/format/clip` — вынесены из острова «Операции ДДС», он их берёт из shared.
- `shared/lib/useUrlState` — состояние острова в адресе (`pushState`, `popstate`).
- `shared/period/PeriodFilter` — проп `layout`: пресеты и кнопка диапазона в разных рядах.

#### Files changed
- `site/assets/sticky_table.js`, `site/assets/sticky_table.d.ts` — new
- `site/assets/pages/marketplace_economics.js` — modified (берёт `stickyTable`)
- `site/assets/react/shared/ui/SortLink.tsx`, `sort.ts`, `sort.test.ts` — new
- `site/assets/react/shared/filters/CheckListPicker.tsx`, `SearchBox.tsx` — new
- `site/assets/react/shared/format/clip.ts`, `site/assets/react/shared/lib/useUrlState.ts` — new
- `site/assets/react/shared/period/PeriodFilter.tsx` — modified (`layout`)
- `site/assets/react/modules/cash/features/transactions-list/FilterBar.tsx`, `filters.ts` — modified (общие `SearchBox`, `clip`)

#### Definition of Done
- [x] общие части не знают про «Экономику SKU»
- [x] Twig-страницы с `data-economics-table` и остров «Операции ДДС» собираются и ведут себя как раньше
- [x] чистая логика покрыта vitest

#### Checks
- `npm run lint` — 0 замечаний
- `npm run test:unit` — 21 файл, 249 тестов
- `vite build` (в отдельный каталог) — собрано
- `tsc --noEmit` вне `_legacy/` — ошибок нет (справочно: скрипта typecheck в проекте нет)

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none
- MINOR fixed: неиспользуемый импорт `FormEvent` в `FilterBar.tsx` после выноса `SearchBox`
- FOLLOW-UP: «Unit — Экономика» на `SortLink`; «Операции ДДС» на `useUrlState`

#### External review
- required: no (раунд на handoff)

#### Risks / reviewer focus
- `sticky_table.js`: перехват клика по ссылке копии шапки меняет путь перехода на Twig-страницах
  (раньше — переход по ссылке копии, теперь — `click()` исходной ссылки с тем же адресом)
- стрелки вверх/вниз в окне с флажками перехватывает `usePopover` — переключение радио «режим тегов» стрелками влево/вправо

#### Next
- continue to Stage 3 automatically
