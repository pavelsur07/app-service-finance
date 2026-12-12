# Stage 4: страница на острове, старое удалено

## Какую задачу решаем

Остров готов, но страница всё ещё рисует список в Twig и держит HTML-действия и `cash_transactions.js`.
Две реализации одного экрана запрещены (CLAUDE.frontend.md): переключаем страницу и удаляем старое.

## Что будет результатом

- `CashTransactionIndexController` — только shell: проверяет фильтры адреса (неверные — flash и редирект, как
  раньше) и отдаёт пропсы острова: токен `cash_api`, право записи, счета, дерево статей, валюты, контрагенты
  до поиска (выбранный + 20 по алфавиту), месяц просроченной проверки. Список не читает.
- `transaction/index.html.twig` — `data-island="cash-transactions"` + `vite_entry_*('cash_transactions_page')`.
- Удаляются: шаблоны `_filters`, `_table`, `_row`, `_ai_suggestion`, `_bulk_delete_modal`, `_create_from_modal`,
  `_auto_rule_modal`, `cash_transaction_auto_rule/_auto_rule_modal_body`; `assets/pages/cash_transactions.js` и
  его подключение; HTML-маршруты, которыми пользовалась только эта страница: `cash_transaction_bulk_delete`,
  `cash_category_suggestion_accept|dismiss`, `cash_transaction_auto_rule_match_one|apply_one`,
  `cash_transaction_create_from`; puppeteer-тест старого JS (`tests/e2e/cash-transactions.*`).
- Остаются: `_delete_modal` (карточка операции), `_tabs`.
- Тесты старых маршрутов: сценарии, которых нет в API-тестах, переносятся на API; HTML-проверки страницы
  списка — на пропсы shell или на API.
- `ARCHITECTURE.md` (Cash): API операций ДДС, CSRF `cash_api`, остров.

## Что считаем выполненной работой

Регрессия `tests/Functional tests/Unit` по затронутому (Cash, Finance, Company, Settlement, Mcp) зелёная;
PHPStan, CS, twig-гейт, lint/build/vitest зелёные; страница на стенде открывается и работает: фильтры, адрес,
«Назад», пагинация, удаление, удаление выбранных, автоправило, подсказка ИИ; скриншоты до/после.

## Чек-лист приёмки

- [x] Страница без JS-ошибок в консоли; вид совпадает со старым (скриншоты).
- [x] Неверный фильтр в адресе — flash и редирект на страницу без фильтров (как раньше).
- [x] Переход из отчёта ДДС (`projectIds`, `centerIds`, `includeChildren`) показывает те же операции.
- [x] Старые маршруты удалены, ссылок на них нет (`debug:router`, grep).
- [x] Шаблоны `_delete_modal`, `_tabs` работают на своих страницах (`_filter_bar` оказался только у этой страницы — удалён).
- [x] Все гейты зелёные.

## Итог

DONE 12.12.2026.
- Регрессия `tests/Functional/{Cash,Finance,Company,Settlement,Mcp} tests/Unit/Cash tests/Architecture` — OK,
  1238 тестов. PHPStan по Cash и изменённым тестам — No errors (из baseline убраны записи удалённого теста и
  ставшие лишними `assertCount`); CS, twigcs, lint:twig, eslint, tsc (кроме 3 прежних ошибок `_legacy/`),
  vite build, vitest 211, `api:types:check` — зелёные.
- Новые тесты: `CashTransactionPageShellTest` (пропсы своей компании, архивный выбранный контрагент первым,
  неверный фильтр → redirect, старых маршрутов нет); `testSameDayRowsHaveStableOrderAcrossPages` (красный до фикса).
- Тесты старых маршрутов перенесены на API или пропсы; автоправило одной операции — unit на
  `ApplyAutoRuleToTransactionAction`. Без серверного теста остались чисто клиентские вещи: шапка «Сумма, ₽» только
  при всех рублёвых строках и сборка ссылки экспорта из адреса — проверены на стенде.
- Стенд (своя БД `asfc_dev`, фикстуры + 24 копии операций): список, Отток, счёт → чип, «Назад», страница 2,
  меню строки у нижнего края, стрелки/Esc, автоправило, удаление, удаление выбранных, «Ещё фильтры» → USD,
  период, пилюля с поиском (стрелки/Esc), `?accountId=bad` → «Сбросить фильтры», `?projectIds=bad` → redirect.
  Ошибок консоли 0. Снимок «до» (17acbe1cd) и «после» совпадают.
- Найдено на стенде и исправлено:
  - меню строки у низа экрана закрывалось само: фокус на пункт прокручивал страницу, а прокрутка закрывала меню —
    фокус без прокрутки, меню на прокрутке едет за кнопкой, а не закрывается;
  - Esc и стрелки в меню роняли Bootstrap (`dataApiKeydownHandler` ловит их на любом `.dropdown-menu` в фазе
    захвата и не находит `data-bs-toggle`) — общий `shared/ui/useMenuKeys` слушает window раньше; переведены
    `usePopover`, `PeriodFilter` и `BudgetDropdown` (там та же ошибка была и раньше);
  - у операций одного дня порядок не был задан — добивка `t.id DESC` в `createFilteredQueryBuilder` (список и
    экспорт), иначе строки задваивались между страницами.
- Отклонение от плана: `_filter_bar` удалён — у документов ОПиУ на него была только ссылка в комментарии.
