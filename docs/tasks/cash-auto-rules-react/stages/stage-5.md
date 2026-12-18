# Stage 5: переключение страниц на острова и handoff

stage_base_commit: 87ac30ef6 (5a идёт параллельно Stage 4; удаление старых шаблонов — после Stage 4)

## 5a. Бэкенд-переключение
- Все GET-страницы раздела (index, new, edit, check, quality, company_quality, coverage_operations,
  candidates, merchant_aliases) — те же маршруты, имена, пути и права; контроллер только резолвит
  активную компанию, для `{id}` проверяет правило у компании (404 как раньше; quality — ещё ревизию,
  если это дёшево через готовый сборщик), и рендерит одну оболочку
  `templates/cash_transaction_auto_rule/island.html.twig`: `base.html.twig`, title страницы,
  `<div data-island="cash-auto-rules" data-page="…" data-props="{{ props|json_encode|e('html_attr') }}">`,
  `vite_entry_link_tags/script_tags('cash_auto_rules_page')` (образец — `templates/transaction/index.html.twig`).
- Пропсы (`assets/react/modules/cash/features/auto-rules/types.ts`): все — `csrfToken` (`csrf_token('cash_api')`
  как у «Операций ДДС»), `canWrite` (`is_granted(FINANCE_WRITE)`); list — `categories` (как у «Операций ДДС»);
  check — `ruleId`; quality — `ruleId, revision, metric`; coverage — `metric`;
  form — `ruleId?` и `query: {candidate?, fromTransaction?, exclusion?}` из адреса.
- Удалить HTML POST: new/edit POST (оставить GET), disable, delete, enable, candidate_dismiss,
  phrase_request, POST merchant_aliases; удалить ставший мёртвым PHP (Twig-only сборщики, формы
  `CashMerchantAlias*Type`, если больше не нужны, `processForm`-ветки только для HTML).
  Не удалять сейчас: `templates/cash_transaction_auto_rule/*.twig` (кроме нового island) и
  `assets/controllers/auto_rule_conditions_controller.js` — их читает Stage 4; перечислить в отчёте.
- Тесты: HTML-тесты раздела (`tests/Functional/Cash/Controller/CashTransactionAutoRule*Test`,
  `CashMerchantAliasControllerTest`, `SoftDeleteExclusionRegressionTest` :115–172) — каждую проверку
  данных/правил/прав/идемпотентности перенести на API-тесты (`tests/Functional/Cash/Api/AutoRule/`), если её
  там ещё нет; селекторы вёрстки не переносить. Добавить `CashAutoRulePageShellTest`: каждая страница
  — 200, `data-page`, пропсы, права (403 без R там, где было), 404 чужого правила. Затем удалить
  перенесённые HTML-тесты.
- `ARCHITECTURE.md` (раздел «## Модуль Cash»: страницы раздела — острова, API `/api/cash/auto-rules/*`,
  права, поток формы), `docs/architecture/changelog.md` — одна строка. Снимок маршрутов
  (`docs/tasks/cash-controller-remediation/routes-baseline.json`) — если его проверяет тест, обновить.

## 5b. Handoff (делает основной агент)
Удаление старых шаблонов и Stimulus; скриншоты стенда; полные гейты; ревью в свежей сессии;
внешнее ревью; push, PR, Ready, вопрос «merge and deploy».

## Чек-лист приёмки
- [ ] все маршруты раздела отвечают прежними путями/именами/правами; меню и входящие ссылки работают
- [ ] HTML POST удалены, мёртвого PHP нет
- [ ] проверки HTML-тестов перенесены на API, shell-тест зелёный
- [ ] PHPStan/CS чисто; тесты Cash зелёные
- [ ] ARCHITECTURE.md и changelog
