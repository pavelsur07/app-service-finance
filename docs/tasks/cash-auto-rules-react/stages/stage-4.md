# Stage 4: остров формы правила

stage_base_commit: 87ac30ef6

## Задача
Форма «Новое правило» / «Редактирование правила» на React (`data-page="form"`), 1:1 по поведению
Twig-формы (`templates/cash_transaction_auto_rule/new|edit|_form*.twig`) и Stimulus
`assets/controllers/auto_rule_conditions_controller.js`, на API Stage 2
(`GET /api/cash/auto-rules/form`, `POST …/preview`, `POST …/save`).

## Результат
`assets/react/modules/cash/features/auto-rules/form/`: Widget (загрузка формы, скелет как в Stage 3),
View, `conditions.ts` (+ `conditions.test.ts`: матрица «поле × оператор» по версии сравнения из
`options`, сброс оператора/значения при смене поля, valueless, between, сводка условий),
редакторы условий по группам, пикеры статьи / контрагента / проекта / ЦФО, карточка операции-источника.
Пропсы острова: `{csrfToken, canWrite, ruleId?: string, query: {candidate?, fromTransaction?, exclusion?}}`
(`query` уходит в GET формы; Stage 5 оболочки передадут его из адреса).

## Поток
1. «Проверить» → preview. 422 `validation_failed` — ошибки у полей по `fields` (пути формы,
   `conditions.N.x`), общая — сверху; фокус на первое поле с ошибкой.
2. Успех — блоки PreviewImpact и PreviewDiagnostics (из Stage 3), предупреждение
   `opposite_direction`, кнопка `confirm_label`.
3. Любое изменение значений после проверки снимает подпись и кнопку подтверждения
   (нужно проверить снова) — как сейчас.
4. Подтвердить → save с `draft_id` и `confirmation`; 200 → переход на список; 422
   `confirmation_failed` — текст и сброс подписи.
5. Двойной клик / повтор не создаёт дубль: кнопки `disabled` на время запроса, токен один.

## Загрузка и доступность
Скелет формы (`SkeletonBar`) через `useDelayedBusy`; «Проверяю…» / «Сохраняю…» на кнопках;
`aria-live="polite"` для сводки условий и результата проверки; ошибки связаны с полями
(`aria-invalid`, `aria-describedby`). `canWrite=false` — форма только для просмотра без кнопок.

## Что считаем выполненным
Все поля и подсказки Twig-формы на месте (inventory §6), матрица операторов совпадает с серверной;
lint / test:unit / tsc (без новых ошибок) / build — зелёные.

## Итог (18.12.2026)
`form/`: conditions.ts (+12 тестов), RuleFormWidget/View, ConditionsEditor, pickers; CategoryTreePicker и
FilterPill получили необязательные пропсы (прежние вызовы без изменений). lint 0; vitest 308; tsc — только
3 старые ошибки `_legacy`; build 0. Устаревшая проверка скрывается целиком; оператор сбрасывается, только если
недопустим для нового поля (как Stimulus). Smoke — на стенде в Stage 5.

## Чек-лист приёмки
- [ ] new, edit (отключённое → режим automatic), fromTransaction (карточка операции), candidate, exclusion
- [ ] условия: добавить/удалить по группам, смена поля сбрасывает оператор, between, valueless, фразы
- [ ] статья фильтруется по направлению, группы не выбираются; ЦФО архив только сохраняется
- [ ] ошибки по путям, сброс подписи при правке, confirmation_failed
- [ ] lint / test:unit / build
