# marketplace-funnel-react — handoff

**Branch:** `feat/marketplace-funnel-react`

## Migrations
- нет

## Public API / contract changes
- новые `GET /api/marketplace-funnel` и `/export`

## Checks
- функциональные тесты воронки, экономики SKU и доступа — OK; unit — 5526 OK; vitest — 592 OK
- PHPStan: полный прогон без ошибок в коде, итоговые файлы — точечно; CS, strict_types, twigcs, lint:twig, typecheck, eslint, сборка — OK

## Reviews
- internal (отдельная сессия): 0 BLOCKER, 0 IMPORTANT, 7 MINOR — исправлены
- external (Codex): 1 раунд, 0 BLOCKER, 1 IMPORTANT, 1 MINOR — исправлены, fixed without re-run; ревьюер видел только дифф

## Risks, limitations, follow-ups
- xlsx после смены компании в другой вкладке открывает JSON 409 — так же у «Экономики SKU»; чинить вместе
- когда по отбору нет товаров, вместо строки «Итого» — заглушка
