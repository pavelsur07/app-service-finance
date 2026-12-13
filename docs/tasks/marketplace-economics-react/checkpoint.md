# Checkpoint — marketplace-economics-react

- **Ветка:** `feat/marketplace-economics-react` (от `master` `23b8c5035`)
- **Stage 1** (API + сортировка) — DONE, коммит `9d7791170`
- **Stage 2** (общие части фронта) — DONE
- **Stage 3** (остров) — DONE, smoke — в Stage 4
- **Stage 4** (переключение страницы) — в работе

## Следующее действие
4.1 — `sku.html.twig` → shell с островом, `SkuEconomicsController` без разбора фильтров,
`?format=xlsx` → redirect на API экспорта; затем перевод HTML-проверок тестов на API + тест shell.

## Окружение проверок
- PHP: образ `app-service-finance-site-php-cli`, сеть `app-service-finance_default`, БД `app_test_mer` на `asfr-pg`
- node: `node:24-alpine`, `node_modules` принадлежит root — временные каталоги vite в tmpfs
- push и Draft PR — одним шагом на handoff
