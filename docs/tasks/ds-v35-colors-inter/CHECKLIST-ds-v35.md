# Чек-лист приёмки ДС v3.5

## Токены
- [ ] `git diff --stat` соответствует патчу (18 файлов); Manrope нигде не остался (`grep -ri manrope apps` пусто)
- [ ] Шрифт Inter: `document.fonts.check('400 13px Inter')`, ₽ и € отображаются (latin-ext), внешних запросов нет
- [ ] `node build/tokens.mjs --check` без расхождений; `npm test` в пакете ДС зелёный
- [ ] `color-primary` = `#1d4ed8`, hover `#1a40b0`, active `#173590`; `color-accent` = `#B00020`
- [ ] `danger-*` красные (`#9a001b` / `#fdecee` / `#f0c2c9`), оранжевых в ошибках нет
- [ ] Новых hex вне `tokens/ds-v3.tokens.json` в `apps/` нет

## Контраст (`contrast.md`)
- [ ] Весь текст ≥ 4,5:1, нетекстовые элементы ≥ 3:1 (проверено по разрешённым токенам)
- [ ] Рамка поля `border-strong` = `#8791ab` (3,1:1)
- [ ] Третичный текст `#606984` не заметно хуже вторичного (иерархия сохраняется размером и весом)

## Экраны (account и admin, 1440)
- [ ] Вход: кнопка синяя, ошибки полей красные с иконкой и текстом, фокус синий
- [ ] Главная и оболочка: меню, шапка, хлебные крошки без navy-остатков
- [ ] «Пользователи»: вкладки, поиск, статусы, меню строки, Drawer и диалоги — без оранжевого в ошибках
- [ ] Суммы без красного; расход со знаком «−» обычным цветом
- [ ] Скриншоты до/после приложены

## Тесты
- [ ] `make front-typecheck front-lint front-test front-build`
- [ ] `make front-e2e MODE=preview`
- [ ] `design-system.spec.ts`: `rgb(29, 78, 216)` в account и admin
- [ ] `users.spec.ts` «keeps compact columns legible…» (admin) зелёный на 1280/1360/1440
- [ ] `front-auth-e2e` один раз на handoff

## Документы
- [ ] `docs/design-system/v3/README.md` — правила v3.5
- [ ] `docs/plan/ds-v3.md` — запись в Changelog; тёмная тема отмечена как долг
- [ ] `KpiCard delta: down` — открытый вопрос в описании PR
