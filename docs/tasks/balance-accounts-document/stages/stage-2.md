### Stage 2: интерфейс счетов — DONE

**Risk:** MEDIUM
**Stage base commit:** `3b9509a77`
**Work items:** 2.1–2.4

#### What was done
- Остров `balance-accounts`: дерево с суммами групп, отбор, поиск, окна создания, правки, архива, удаления и восстановления остатков.
- `/balance/accounts/new` и `/{id}/edit` — переход на список с окном; POST-маршруты, Twig-форма и `BalanceAccountType` удалены.
- `segment-tabs.css`: переключатель с числами вынесен из стилей «Сделок», правила прежние.
- `CategoryNameCell`: строка без ссылки и своя подсказка у числа; прежние экраны получают прежние значения.

#### Checks
- Vitest — 818 тестов, typecheck, lint, build, twigcs — зелёные
- PHPStan `src/Balance` и тестов — без ошибок; `Balance|ModuleMixedRouteGate|ModuleWriteGate` — 430 тестов, один красный исправлен, `BalanceLedgerUiTest` после правки — 38, зелёные
- браузер: 19 сценариев; на 1920/1440/1280/1024/768/390 нет горизонтальной прокрутки

#### Internal review
- IMPORTANT, исправлено: после отказа ввод в поле переводил фокус на следующую ошибку.

#### External review
- не требуется (MEDIUM)

#### Next
- Stage 3
