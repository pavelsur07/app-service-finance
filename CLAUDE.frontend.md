# CLAUDE.frontend.md — правила фронтенда

Symfony + Twig + React + Vite. Workflow — `AGENTS.md`. Правила ниже — для `site/`;
для `apps/` — последний раздел. Эталон визуала — существующий код и токены.

## Гейты

```bash
npm run lint             # eslint: границы модулей, any, «!», @ts-ignore, прямой fetch, правила хуков
npm run typecheck        # tsc --noEmit; vite build типы не проверяет
npm run test:unit        # vitest, в том числе статическая разметка без DOM: assets/**/*.test.ts
npm run build
npm run api:types:check  # если менялся контракт API
make site-cs-twig        # если менялись шаблоны
```

Плюс ручной smoke затронутой страницы. Node — в контейнере `site-frontend`. Чистую
функцию с ветвлениями покрывать тестом рядом с ней. Разметку можно проверять через
`renderToStaticMarkup`. Новая
библиотека (TanStack Query, Zod, jsdom и т.п.) — отдельное одобрение (`AGENTS.md` §3.3).

## Структура

- Код — `assets/react/modules/<module>/features/<feature>/`, точки входа —
  `assets/react/entrypoints/`, общее — `assets/react/shared/`.
- Перед новым компонентом искать готовое в `shared/`: `ui/` (модалка, меню, пагинация,
  сортировка, скелетон, `useDialog`), `filters/`, `period/`, `format/`, `lib/`
  (`useUrlState`, `cn`). Широкая таблица — `assets/sticky_table.js`.
- Для обычных шапок `vf-ops-head`, пустых списков, загрузки и ошибок полей используй
  `PageHeader`, `EmptyState`, `LoadingState` и `FieldError` из `shared/ui`. Статические копии
  разметки проверяет ESLint. Примеры — [общие компоненты](docs/workflow/react-shared-ui.md).
- `_legacy/` — карантин: правка означает перенос экрана в `modules/` с удалением
  старого файла в том же PR. Две реализации не держать.

## React

- Для выбора из справочника обязательны ReferenceField, ReferencePill или ReferenceCell из shared/reference-picker. Собственные окна и переопределение ширины запрещены. См. docs/workflow/react-shared-ui.md.

- Нетривиальная фича — минимум два файла: Widget (хуки, состояние, обработчики) и View
  (только JSX и пропсы).
- Пропсы — `interface` над компонентом. Возвращаемый тип хука — явно.
- **Данные.** Чтение экрана — `useResource` из `shared/lib`. Для POST, дозагрузки
  страниц и несохранённых правок поверх ответа — `apiFetch` из `assets/api/client.ts`
  в своём хуке, с `AbortController`.
  Ошибка убирает данные прежнего отбора. Хук отдаёт безопасные значения (`?? []`,
  `?? null`). Типы ответов — `assets/api/schema.d.ts` или `<feature>.types.ts`.
- Фильтры и страница списка — в адресе (`useUrlState`).
  Для автоматической навигации используй `currentData` из `useResource`. В списках с `total` и `limit`
  см. `usePageCorrection`. Предыдущие `data` при смене адреса годятся только для отображения.
- Экран обрабатывает загрузку, пустоту и ошибку. Кликабельное — `button` или `a`, не
  `div`/`tr`/`th` с `onClick`.
- Модалки и меню — на состоянии React, не чужим JS. `console.log` не коммитить.

## Переход с Twig на React

Клиентские экраны постепенно переводятся на React в `site/`; перенос в `apps/account` —
отдельный этап позже (ADR от 2027-01-01 в `ARCHITECTURE.md`). До него клиентские
бизнес-экраны в `apps/account` не создавать.

- **Новый клиентский экран** — React-остров и JSON API. Новых Twig-страниц с содержимым и
  новых Symfony Form для клиентских экранов нет; Twig — только оболочка острова.
- **Существующий Twig-экран** переводится отдельной задачей или при крупной переделке.
  Мелкая правка и исправление бага перевода не требуют.
- **Сначала контракт:** Request/Response DTO, OpenAPI и коды ошибок (`PATTERNS.md` §19, §25)
  согласованы в плане до кода, затем backend, затем остров.
- **Расчёты и правила остаются в PHP.** API вызывает тот же Action или Query, что и старый
  экран; React не пересчитывает деньги, итоги и права.
- **В `props`** — id из адреса, права, CSRF-токен, подписи Enum. Записи, списки и справочники
  остров читает через API: в `apps/account` Twig-пропсов не будет.
- **Ради переноса в `apps/account`:** адреса API и страниц — константами в `<feature>.api.ts`,
  не по компонентам; `window`, DOM вне острова и глобальные скрипты `site/` в фиче не
  использовать, кроме перехода по ссылке и `shared/`.
- **Замена, а не копия:** Twig-содержимое, FormType, POST-контроллер и JS старого экрана
  удаляются в том же PR. Адрес страницы сохраняется либо старый перенаправляет на новый.
- **Не переводятся:** письма (`templates/notifications`) и легаси-экраны маркетплейсов
  (`CLAUDE.md`, «Legacy-зона»). Админка этим разделом не регулируется.

Эталон: список сделок — `templates/deals/index.html.twig`,
`modules/deals/features/deals-list`, `GET /api/deals`.

## Острова в Twig

- `data-props="{{ props|json_encode|e('html_attr') }}"` — без экранирования это XSS.
- Для стандартного острова с `data-props` используй `mountIsland` из `shared/lib`, пример — `deals_page.tsx`.
  Он ждёт DOM, разбирает JSON, защищает от двойного запуска и оборачивает виджет в `StrictMode` и `ErrorBoundary`.
  Если обязательного `data-page` нет, верни `null` для сохранения серверной разметки.
- Новая точка входа — в `input` файла `vite.config.js`; CSS острова подключает
  `vite_entry_link_tags('<entry>')` в блоке `stylesheets`.

## Стили и деньги

- Клиентские страницы и острова: классы Tabler и `vf-*`, в CSS Modules — токены `--vf-*`
  (`assets/styles/design-tokens.css`). CSS кита там не подключён.
- Админка: классы и semantic-токены `assets/styles/kit/`. Перед удалением или
  переименованием класса найти всех потребителей.
- Цвета и размеры — только токенами, не литералами. Свои копии кнопок, карточек и
  статусов не заводить.
- Деньги в Twig — `vf_money`/`vf_amount`/`vf_money_short`, числа — `vf_number`; копейки
  учёта — `minor|vf_minor(vf_currency_digits(cur))`, иначе валюта без копеек покажет
  сумму в 100 раз меньше. В React — `shared/format` и `Amount`.

## Naming

Компонент — PascalCase, хук — `useX`, типы — `<feature>.types.ts`, CSS Module —
`<Name>.module.css`, папки и имя острова — kebab-case, точка входа — snake_case.

## Приложения `apps/` (account, admin)

Отдельные React 19 SPA; команды, структура и CI — `apps/README.md`.

- Визуал — только из `apps/packages/ds` (`@vashfindir/ds`): токены `--ds-*`, компоненты,
  `formatMoney`. CSS из `site/assets` и `@vashfindir/ui/styles.css` не импортировать.
- Tailwind — раскладка и утилиты на токенах ДС; `bg-[#…]` запрещён.
- Главная кнопка синяя, ошибки — `danger-*` с иконкой и текстом, суммы красным не
  окрашиваются. Тёмную тему не добавлять.
- Новый компонент пакета — только вместе с экраном, которому он нужен.
