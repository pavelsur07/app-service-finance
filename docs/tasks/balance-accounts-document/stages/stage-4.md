### Stage 4: экран документа — DONE

**Risk:** MEDIUM
**Stage base commit:** коммит Stage 3
**Work items:** 4.1–4.4

#### What was done
- Остров `balance-document`: форма черновика, просмотр, окна проведения, сторно, удаления и ухода.
- Расчёты (`documentForm.ts`, `money.ts`) — минимальные единицы и BigInt, без float.
- `/balance/documents/{id}/reverse` ведёт на документ с окном сторно.
- Удалены три шаблона Twig, две формы и `BalanceDocumentMutationController`.
- Общие стили формы вынесены из `deals.css` в `styles/components/docform.css` без изменений.

#### Checks
- Balance и гейты прав — 445 тестов, 3178 проверок, зелёные
- Vitest модуля — 41 тест; typecheck, lint, build — чисто
- PHPStan и CS изменённых файлов, twigcs, lint:twig — чисто
- Браузер: создание → сохранение → отказ → проведение → сторно → удаление; ширины 1920–390 без прокрутки, ошибок JS нет

#### Internal review
- Исправлено: две правки строк подряд затирали друг друга; длинный остаток на 768 px заходил под корзину.

#### Next
- Handoff
