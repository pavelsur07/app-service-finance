# Возвраты в операциях ДДС

Ветка feat/cash-refund-visibility · [PR №3336](https://github.com/pavelsur07/app-service-finance/pull/3336) · [CI](https://github.com/pavelsur07/app-service-finance/pull/3336/checks)

## Что изменилось

1. CashRefundQuery, CashTransactionListQuery, CashTransactionRowResponse и типы OpenAPI. В GET /api/cash/transactions добавлено nullable-поле refund. Статус оплаты учитывает возвраты вне фильтра. Если осталось решение, показываем «Нужно решение по ОПиУ». Разные принятые решения показаны отдельно.
2. CashTransactionPage, контроллеры просмотра и редактирования, transaction/edit.html.twig и _refunds.html.twig. Кнопка в шапке ведёт к разделу под документами. Сначала нужно сохранить изменения операции. TransactionRow.tsx показывает статусы и пункт «Возвраты» в правом меню сразу под «Создать на основании». Если создание скрыто, пункт остаётся перед разделителем. Для переводов действия нет.

Миграций и изменений правил учёта нет. Решения по-прежнему подтверждаются вручную. ПРОД не менялся.

## Проверки и ревью

- make site-accept в изолированном проекте на 443498ae2 — CS, strict types, PHPStan, 5484 Unit, 3614 Integration, 1980 Functional прошли, отпечаток валиден.
- 502 теста UI, ESLint, TypeScript, Vite, повторная генерация типов, TwigCS и проверка 438 шаблонов прошли. На версии с кодом 19 проверок CI прошли.
- Chromium на 375 и 1280 px с тестовыми данными — проверены оба состояния правого меню и блокировка действий в изменённой форме. Можно добавить постоянный браузерный тест порядка пунктов при расширении e2e журнала.
- Независимое внутреннее ревью, один раунд, 0 BLOCKER и 0 IMPORTANT. Внешнее Claude Code, один раунд REVIEW_GREEN, 0 BLOCKER и 0 IMPORTANT.

Для выпуска требуется подтверждение владельца «merge and deploy #3336».
