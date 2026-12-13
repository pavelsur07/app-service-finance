# Checkpoint — marketplace-economics-react

- **Ветка:** `feat/marketplace-economics-react` (от `master` `23b8c5035`)
- **Stage 1** (API + сортировка) — DONE, коммит `9d7791170`
- **Stage 2** (общие части фронта) — DONE, коммит `0b94b0a7f`
- **Stage 3** (остров) — DONE, коммит `4b62b7b6a`
- **Stage 4** (переключение страницы) — DONE, smoke на стенде пройден

## Следующее действие
Handoff: полные гейты по одному → внутреннее ревью в свежей сессии (diff от `23b8c5035`) →
внешнее ревью (`site/bin/external-review.sh 23b8c5035 --effort medium`) → `handoff.md` → push + PR Ready.

## Окружение проверок
- PHP: образ `app-service-finance-site-php-cli`, сеть `app-service-finance_default`, БД `app_test_mer` на `asfr-pg`
- node: `node:24-alpine`, `node_modules` принадлежит root — временные каталоги vite в tmpfs
- push и Draft PR — одним шагом на handoff
