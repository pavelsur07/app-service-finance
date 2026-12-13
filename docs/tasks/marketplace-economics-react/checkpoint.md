# Checkpoint — marketplace-economics-react

- **Ветка:** `feat/marketplace-economics-react` (от `master` `23b8c5035`)
- **Stage 1** (API + сортировка) — DONE, коммит `9d7791170`
- **Stage 2** (общие части фронта) — DONE, коммит `0b94b0a7f`
- **Stage 3** (остров) — DONE, коммит `4b62b7b6a`
- **Stage 4** (переключение страницы) — DONE, smoke на стенде пройден
- **Handoff** — DONE: полные гейты, внутреннее и внешнее ревью, PR #3223 Ready

## Следующее действие
Ждём решение Владельца: «merge and deploy #3223». После — merge → CI → деплой → приёмка на проде
(страница `/marketplace/economics` открывается островом, API отвечает 200).

## Окружение проверок
- PHP: образ `app-service-finance-site-php-cli`, сеть `app-service-finance_default`, БД `app_test_mer` на `asfr-pg`
- node: `node:24-alpine`, `node_modules` принадлежит root — временные каталоги vite в tmpfs
- push и Draft PR — одним шагом на handoff
