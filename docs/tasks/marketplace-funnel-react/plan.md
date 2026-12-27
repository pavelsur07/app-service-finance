# marketplace-funnel-react: «Воронка продаж» на React и меню без «Unit-экономика»

Задание Владельца 2026-12-27: убрать пункт меню «Unit-экономика»; перевести `/marketplace/funnel` на React по аналогии с «Операциями ДДС».

Решения: отчёт Unit Extended остаётся вкладкой «По SKU» раздела «Экономика SKU» — убирается только пункт меню; страницы `/marketplace-analytics/*` подсвечивают «Экономику SKU». Формулы воронки не меняются.

## Stage 1: JSON API и xlsx воронки
Risk: HIGH-LOCAL (новый эндпоинт)
stage_base_commit: e6dc4474b2cdfed02f99aca363c36d52374c625a
Definition of Done:
- `GET /api/marketplace-funnel` и `/export`: те же суммы, конверсии, сортировка и «нет данных», что у Twig-экрана
- ошибки `{error: {code, message, fields?}}`: 422, 409 при смене компании; чужие строки не видны
- функциональные тесты; ARCHITECTURE.md
Work items:
- 1.1 — тесты; 1.2 — запрос, ответ, контроллеры, слушатель ошибок; 1.3 — типы `schema.d.ts`
Reviewer focus: область компании, null ≠ 0, выручка без потери копеек

## Stage 2: React-остров и меню
Risk: MEDIUM
Definition of Done:
- экран в каркасе «Операций ДДС», состояние в адресе; старые ссылки и `?format=xlsx` работают
- загрузка, пустота, ошибка, узкий экран; Twig-вёрстка удалена
- пункта «Unit-экономика» в меню нет
Work items:
- 2.1 — состояние и vitest; 2.2 — Widget/View/таблица; 2.3 — shell, меню, тесты
Reviewer focus: совпадение с прежним экраном, доступность, закреплённая шапка
