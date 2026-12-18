# Stage 3: острова страниц раздела (кроме формы правила)

stage_base_commit: 0f6e759eb (фронт идёт параллельно Stage 2; действия подключаются после его типов)

## Задача
React-острова для страниц: список правил, проверка правила, качество версии, качество компании,
операции покрытия, кандидаты, продавцы в выписках — 1:1 по `inventory.md` (тексты, колонки, ссылки,
пустые состояния), с состояниями загрузки по `plan.md` «Решения» п. 8–9.

## Результат
- `assets/react/modules/cash/features/auto-rules/`: по каталогу на страницу (`list/`, `check/`,
  `quality/` — версия правила, компания, операции покрытия, `candidates/`, `aliases/`), общее —
  `common/`: `autoRules.api.ts` (запросы, типы из `@/api/schema`), `routes.ts` (адреса страниц
  раздела и `/finance/cash-transactions/{id}` для операции), `useResource.ts` (загрузка по строке
  запроса: AbortController, `loading/data/error/invalid`, `reload`), `PreviewImpact.tsx`
  («Что изменится после подтверждения»), `PreviewDiagnostics.tsx` («Диагностика условий»),
  `OperationsTable.tsx` (дата-ссылка, назначение, сумма + пагинация), `LoadState.tsx` (скелет/ошибка).
- Entry `assets/react/entrypoints/cash_auto_rules_page.tsx` + `vite.config`: монтирует
  `[data-island="cash-auto-rules"]`, страница — `data-page` (`list|check|quality|company-quality|
  coverage|candidates|aliases|form`), пропсы — `data-props` (JSON). Тип пропсов каждой страницы —
  в `types.ts`; оболочки Twig (Stage 5) отдадут ровно его: `csrfToken`, `canWrite` и параметры пути
  (`ruleId`, `revision`, `metric`), справочники фильтра списка (`categories` как у «Операций ДДС»).
- Состояние экрана в адресе (`shared/lib/useUrlState`) с прежними именами параметров; в API уходит
  та же строка запроса.

## Загрузка (обязательно)
- Первая загрузка: `shared/ui/Skeleton` (`TableSkeleton` с настоящими заголовками колонок; для
  карточек — `SkeletonBar`), через `shared/lib/useDelayedBusy` (300 мс задержка, 300 мс минимум),
  `role="status"` «Загружаю правила…/проверку…/кандидатов…».
- Повторная: прежние данные `opacity-50` + `aria-busy` + `inert` (как `TransactionsView`).
- Проверка правила (тяжёлый расчёт до 6 мес./200 строк): кроме скелета — строка
  «Проверяю правило на операциях за период…».
- Ошибка: `alert-danger` + «Повторить»; 422/неверный адрес — «Сбросить фильтры» (ссылка на
  страницу без параметров, для списка — без параметров = активные).
- Пустые состояния — тексты страниц (inventory).
- Действия: кнопка `disabled` + «Отключаю…/Удаляю…/Отклоняю…/Отправляю…/Проверяю…» на время запроса;
  подтверждение — `shared/ui/Modal`; итог — уведомление вверху острова (`alert` success/warning,
  `role="status"`), не браузерный alert.

## Список (решения)
Фильтры — пилюли (`shared/filters`: SearchBox для `q`, FilterPill+ListPicker для статуса, действия,
типа операции, CategoryTreePicker для статьи с `includeChildren` при выборе группы,
`shared/period/PeriodFilter` или два date для `from/to` «Статистика с/по»), AppliedFilters со «Сбросить»;
кнопки шапки — «Качество», «Продавцы в выписках», «Кандидаты правил», «+ Добавить» (только canWrite);
меню строки — `shared/ui/DropdownMenu` (пункты записи — только canWrite).

## Что считаем выполненным
Все 7 страниц рендерят данные Stage 1 API 1:1; действия подключены к API Stage 2; `npm run lint`,
`npm run test:unit` (vitest на чистую логику: разбор/сборка фильтров списка, тексты, проценты, если
считаются на фронте), `npm run build`, `api:types:check` — зелёные.

## Итог (18.12.2026)
7 страниц + общие `common/` (useResource, LoadState, PreviewImpact/Diagnostics, OperationsTable,
ConfirmDialog, Notice), entry `cash_auto_rules_page`. Типы действий — из `schema.d.ts`.
lint 0; test:unit 296 OK; tsc без новых ошибок; vite build 0. Smoke в браузере — Stage 5 (нужны оболочки).
Отступления: «Создать первое» только при canWrite; после действий — без перехода, данные перечитываются.

## Чек-лист приёмки
- [ ] список: фильтры в адресе, «Назад», пагинация 50, метрики по ревизиям со ссылками и aria-label,
      меню и окна, пустые состояния, скелет/бледнение/ошибка
- [ ] проверка: форма периода/лимита, сводка, разбивки, строки с планом и статусом, impact и
      диагностика, 422 → текст ошибки
- [ ] качество версии/компании/покрытие: вкладки метрик, примечания, таблицы, ссылки
- [ ] кандидаты: 4 блока, отклонение, поиск фраз, якоря `#phrase-search`, `#phrase-review`,
      `#verified-candidates`
- [ ] продавцы: форма привязки с пикером контрагента, влияние, привязать/снять, пагинация 25
- [ ] lint / test:unit / build / api:types:check
