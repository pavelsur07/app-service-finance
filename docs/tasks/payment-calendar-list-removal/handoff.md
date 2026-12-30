# Handoff: платёжный календарь только лентой

PR #3389, база `85bc566d9`. Миграций нет, расчёт прогноза не изменён.

## Проверки
- Полный прогон до правок ревью: functional 2293, integration 3671, unit 5547 — OK.
- После правок: `Integration/Cash/Service/PaymentPlan` 68, API и страница календаря, unit 5547, PHPStan (изменённые файлы), CS — OK.
- Фронт: typecheck, lint, vitest, сборка — OK. Браузер (1440 и 390 px) — 12/12.

## Ревью
- Внутреннее: 0 BLOCKER, 1 IMPORTANT, 7 MINOR — исправлены; ограничения старых ссылок описаны в плане.
- Внешнее: 1 раунд, 0 BLOCKER, 1 IMPORTANT, 1 MINOR — исправлены без повторного раунда. Ревьюер видел только дифф.

## После выпуска
Проверить: контейнеры, `/finance/payment-calendar` и `/finance/payment-calendar/new` (404 после входа), новые ошибки GlitchTip.
