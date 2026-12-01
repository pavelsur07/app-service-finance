# Checkpoint — cash-transfer-edit

- Ветка: `feat/cash-transfer-edit`, base `master` d8bc10f8e.
- Baseline: `phpunit --filter 'CashTransfer|CreateCashTransferAction'` — 29 OK.
- Stage 1 (backend) — готов: Action, Facade, `amend()`, `getVersionToken()`,
  `CashTransferGuard`, тесты (52 OK), PHPStan/CS по изменённым файлам чисто.
- Следующее: Stage 2 — форма edit, `CashTransferEditController`, шаблон,
  кнопка на show, функциональные тесты.
