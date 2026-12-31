### Stage 1: API счетов — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `c48286384`
**Work items:** 1.1–1.4

#### What was done
- `/api/balance/accounts`: список, создание, правка, архив, возврат, удаление, восстановление остатков.
- `BalanceApiSubscriber`: CSRF и единый формат ошибок `/api/balance/*`.
- `LedgerQuery::accounts(withUsage: true)`: `has_postings` и `deletable` одним запросом.

#### Checks
- baseline: `phpunit --filter Balance` — 390 тестов, зелёные
- targeted: `BalanceAccountsApiTest`, `BalanceApiSubscriberTest`, `ModuleWriteGateCoverageTest` — зелёные
- PHPStan `src/Balance` и тестов — без ошибок; CS — чисто; `schema.d.ts` перегенерирован

#### Internal review
- BLOCKER/IMPORTANT: нет. Сервисы учёта не менялись. Чужой id — 404, компания в каждом запросе.

#### External review
- раунд на handoff: рукописный дифф около 500 строк без тестов и сгенерированных типов

#### Next
- Stage 2
