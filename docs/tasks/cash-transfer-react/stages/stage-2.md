# Stage 2 — страницы на React

- Остров `cash-transfer-pages`: создание, просмотр, правка, удалённые. Старые Twig-страницы, HTML POST и `cash_transfer.js` удалены.
- В одной валюте сумма поступления повторяет списание и не вводится.
- Перечитывание страницы после «Назад» вынесено из документа ОПиУ в `shared/lib/useReloadOnReturn`.
- Браузер: `tests/e2e/cash-transfer-island.e2e.cjs` — 17 проверок, 1440 и 390 px.
