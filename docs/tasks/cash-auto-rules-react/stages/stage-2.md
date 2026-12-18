# Stage 2: API изменений и формы правила

stage_base_commit: 0f6e759eb

## Задача
Перенести все изменяющие действия раздела и форму правила (новое/изменение) в JSON API, сохранив
проверки, тексты ошибок, подписи подтверждения и идемпотентность. HTML-страницы пока живут.

## Результат
Эндпоинты `api_cash_auto_rule_*` (CSRF — общий `cash_api` в `X-CSRF-Token`, проверяет
`CashApiCsrfListener` по имени маршрута), тесты, `schema.d.ts`.

## Контракт
Действия (все `FINANCE_WRITE`, чужое/нет — 404):
- `POST /api/cash/auto-rules/{id}/disable` → 200 `{item}` — строка списка в формате
  `GET /api/cash/auto-rules` (для обновления на месте) или 204, если так проще и строку
  перечитает список; повтор — без изменений (Action идемпотентен).
- `DELETE /api/cash/auto-rules/{id}` → 204 (аудит DELETE как у HTML).
- `POST /api/cash/auto-rules/candidates/dismiss` `{key, search?}` → 200 `{message: 'Кандидат отклонён.'}`;
  те же проверки, что у HTML (key 64-hex, кандидат существует, отклонённый — идемпотентно).
- `POST /api/cash/auto-rules/candidates/phrases` `{target, purpose?, rule?, revision?}` →
  200 `{status, tone: success|warning, message}` — тексты flash HTML-контроллера; DomainException →
  422 с текстом.
- `POST /api/cash/auto-rules/merchant-aliases/preview` `{merchant, counterparty_id, unlink: bool}` →
  `{candidate_count, ambiguous, preview: CashAutoRulePreviewView}` (тексты и comparison/period-подписи
  — как у страницы); `POST …/merchant-aliases/link` и `…/unlink` `{merchant, counterparty_id}` →
  `{message}`; ошибки Action — 422 с текстом.

Форма правила (`ROLE_USER`; `?candidate|fromTransaction|exclusion` — `FINANCE_READ`; preview/save — `FINANCE_WRITE`):
- `GET /api/cash/auto-rules/form?id=&candidate=&fromTransaction=&exclusion=` → значения формы
  (как их подготовили бы New/Edit-контроллеры: `editableDraft`, DISABLED→AUTOMATIC при правке,
  prefill операции, `CashRuleCandidateDraft::fill/addExclusion`, 404 с прежними текстами), варианты
  выбора (режимы, действия — UPDATE только если правило уже UPDATE; типы операции в порядке
  Отток/Приток/Любое; статьи дерева с уровнем, родителем, направлением (`CashflowCategoryTreeBuilder::flow`)
  и признаком «нельзя выбрать» (группы, кроме сохранённого значения); проекты с уровнем и disabled у
  групп; ЦФО с меткой «Имя [КОД]» и архивным текущим « — архив, только сохранение»; счета «Имя (ВАЛ)»;
  версии сравнения; группы; поля с подписями формы и списками операторов для версии 1 и 2;
  операторы с подписями формы, `valueless`, `phrase_list`), контрагенты значений с меткой
  (включая архивные через keep_id), карточка операции-источника, заголовок страницы.
- `POST /api/cash/auto-rules/preview` `{rule_id?, values}` → данные проверяются **той же
  Symfony-формой** `CashTransactionAutoRuleType` (`createForm(..., ['csrf_protection' => false])`
  и `submit()` массива в формате формы), затем `validatePairTarget` и `processForm`
  (переделать его вход: intent/confirmation параметрами, а не Request; HTML-контроллеры
  подстроить). Ошибки → 422 `{error:{code:'validation_failed', message, fields}}`, ключи
  `fields` — путь поля формы через точку (`name`, `cashflowCategory`, `conditions.0.value`),
  ошибки формы целиком — ключ `''` или `message`. Успех → `{draft_id, confirmation,
  opposite_direction, confirm_label: 'Подтвердить и включить'|'Подтвердить и сохранить',
  preview: CashAutoRulePreviewView}`.
- `POST /api/cash/auto-rules/save` `{rule_id?, draft_id, confirmation, values}` → та же форма,
  затем `SaveCashTransactionAutoRuleAction`; успех → 200 `{ok: true}`; DomainException
  («Форма изменилась…», «Набор или версия правил изменились…») → 422
  `{error:{code:'confirmation_failed', message}}`. Повтор того же токена — успех.
- Формат `values` — snake_case-зеркало полей формы; конвертацию в данные формы делает
  один класс (Request DTO → массив формы).

## Что считаем выполненным
- Все проверки HTML-тестов формы, правки, создания из операции, кандидатов (режим черновика),
  продавцов (устаревшая подпись) повторены на API: тексты ошибок, 404, идемпотентность.
- CSRF: изменяющий запрос без `X-CSRF-Token` — 403 `{error}`.
- PHPStan/CS — чисто, регресс раздела зелёный.

## Итог (18.12.2026)
16 маршрутов `api_cash_auto_rule_*` (9 новых). Форма проверяется той же `CashTransactionAutoRuleType`
(`submit()`, csrf формы выкл.), общая логика — `CashAutoRulePage`; New/Edit/Dismiss/PhraseRequest
переведены на неё. disable/delete — 204. `preview.diagnostics` nullable (у влияния продавца её нет).
Тесты API — OK 22/837; регресс HTML — OK 61/907; Api целиком 56/1423; CS, PHPStan — чисто;
`api:types:check` — OK. Ревью: права, IDOR, подпись и идемпотентность не ослаблены; BLOCKER/IMPORTANT нет.

## Чек-лист приёмки
- [ ] disable/delete: успех, повтор, чужое 404, без права 403, без токена 403
- [ ] dismiss/phrases: тексты, 404/422, идемпотентность
- [ ] aliases preview/link/unlink: alert неоднозначности, инвалидация подписи правила
- [ ] form GET: new, edit (disabled→automatic), fromTransaction, candidate (verified → mode disabled),
      exclusion; 404-тексты; варианты выбора
- [ ] preview: ошибки по путям (пустое имя, статья, группа-статья, ИНН, пара проект/ЦФО, дубль условий),
      opposite_direction, подпись
- [ ] save: успех, повтор тем же токеном, устаревшая подпись → confirmation_failed
