### Stage 2: правка операции пересопоставляет — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `302d376ed`
**Work items:** 2.1, 2.2

#### What was done
- `UpdateCashTransactionAction` (не batch): после пересчёта остатков `releaseIfStale()` → `flush()` → `matchForTransaction()` → `flush()` в той же транзакции.
- `UpdateCashTransactionPlanMatchTest`: случай Владельца (приход RUB → расход USD закрывает USD-план), правка в пределах допуска сохраняет связь, смена направления снимает и возвращает PLANNED, смена суммы перепривязывает к подходящему плану, повторная правка — одна связь.
- ARCHITECTURE.md (Cash: плановые платежи), changelog 2.386.

#### Checks
- UpdateCashTransactionPlanMatchTest — на старом коде 4 из 5 красные, на новом 5/5 зелёные.
- `phpunit --filter 'Cash|Settlement'` — 2201 тест, 76 падений: все в импорте/загрузке файлов (`Failed to write storage file`, каталог `site/var/storage` принадлежит root) и их следствия; к изменению не относятся, сверено прогоном на base.
- PHPStan, CS изменённых файлов — чисто.

#### Internal review
- 0 BLOCKER, 0 IMPORTANT.
- FOLLOW-UP: удаление операции не снимает связь (план остаётся PAID); `updated_at` операции не обновляется при правке (замечено на проде 21.12).
