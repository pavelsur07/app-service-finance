# Дизайн-система «Ваш Финдир» — эталон визуала

> **apps (`apps/account`, `apps/admin`)** — с 2026-11-15 эталон другой: ДС v3.4,
> `docs/design-system/v3/` (план — `docs/plan/ds-v3.md`). Всё ниже относится к `site/`.

Источник истины для визуала обоих интерфейсов (решение Владельца 2026-10-11):
легаси (`_layout/legacy.html.twig`, Tabler) и нового слоя (`_layout/app.html.twig`,
React). Старый `site/ui-kit/` удалён; CSS нового слоя — реализация в
`site/assets/styles/kit/`. С 2026-10-12 новый слой тоже на DS: значения токенов
кита взяты с листов (`docs/plan/ds-new-layer.md`, реестр — `ds-new-layer-pages.md`).

## Листы (`sheets/*.dc.html`)
Исходники листов из дизайн-канваса. Это HTML с разметкой Design Component:
- `{{...}}`, `<sc-for>`, `<sc-if>`, `<x-dc>`, `class Component extends DCLogic` — служебная часть канваса, её игнорировать;
- значения берутся из `<style>` и инлайновых стилей (цвета, размеры, отступы, радиусы), тексты правил — из разметки.

| Лист | О чём |
|---|---|
| DS-Tokens | цвета, типографика, отступы, радиусы, тени |
| DS-Controls | кнопки, поля, select, checkbox и т. п. |
| DS-Table | таблицы: заголовки, плотность, итоги, пустое состояние |
| DS-Money | форматирование денег и чисел |
| DS-Tabs | вкладки и счётчики |
| DS-Feedback | алерты, статусы, пустые состояния |

Просмотр: открыть в браузере не получится без канваса — читать как исходник.
Если лист читается плохо, приложить скриншот листа из канваса вместе с файлом.

## Экраны (`screens/*.dc.html`)
- `OperationsLive.dc.html` — «Операции ДДС» как в коде на 2026-12-19 (Twig-лейаут + остров
  `cash-transactions`), точка отсчёта для сравнения.
- `OperationsNext.dc.html` — целевой вид «Операций ДДС» после доработки; задача —
  `docs/tasks/dds-operations-next/TASK.md`, снимки состояний — `screens/ops-refs/`.
  Новые стили — в блоке `НОВОЕ` внутри `<style>`; остальной CSS — выжимка из Tabler и `site/assets/styles`,
  её не переносить.
- `PaymentCalendarNext.dc.html` — целевой вид «Платёжного календаря» (таймлайн); задача —
  `docs/tasks/payment-calendar-timeline/TASK.md`, снимки состояний — `screens/cal-refs/`.
  Новые стили — в блоке `НОВОЕ` внутри `<style>` (`vf-cal-*`); остальной CSS не переносить.
- `Operations.dc.html`, `Filters.dc.html` — прежний эталон этой страницы (октябрь 2026), для доработки не брать.
Реальная страница — остров `site/assets/react/modules/cash/features/transactions-list/`
(оболочка — `site/templates/transaction/index.html.twig`).
