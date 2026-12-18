# Бюджет ОПиУ — handoff

Branch `feat/budget-react-pages` · [PR #3260](https://github.com/pavelsur07/app-service-finance/pull/3260) · base `master`.

## Результат

- `/finance/budget` — React-список, архив, выбор года, создание пустого варианта, копии или варианта из факта, подтверждения статусов.
- `/finance/budget/versions/{id}` — React-шапка, переименование, права, статусы, индикатор сохранения, экспорт и помощники с существующей сеткой.
- `/finance/budget/plan-fact` — React-фильтры, месяцы/кварталы, раскладки, сворачивание групп, итоги, сравнение и ссылки на отчёт. Мобильное представление с переключением сводки и периодов.
- Общая оболочка `budget/island.html.twig`, entry `budget_page`. Визуал и компоненты по примеру «Операций ДДС».
- Миграций и изменений JSON API или финансовых формул нет. Навигация использует текущие GET-маршруты, создание и статусы — существующие POST-формы с CSRF и серверным редиректом.

## Checks

- `make site-accept` — exit 0, valid true. PHPStan, CS Fixer, strict types; PHP unit 5411, integration 3507, functional 1836. Проверен код `0ae282c11`.
- Frontend lint, build, 323 unit-теста; Twig lint 427; тестовый Chromium smoke всех трёх страниц (HTML функциональных тестов и контролируемые ответы API).
- Дополнительный `tsc --noEmit`: три существующие ошибки `_legacy/Dashboard`, ошибок Budget нет. Штатные frontend-гейты прошли.
- CI на коде `0ae282c11` — success (run 50376582413). Ошибка PHPStan и сетевые сбои checkout устранены/повторены.

- После обновления `master` на `9146ddd9a` разрешён конфликт только в changelog; бюджетный код идентичен проверенному. В новой базе повторены 171 PHP-тест Budget, focused PHPStan, frontend lint/build/unit (323), Twig (427), Chromium smoke. Миграций относительно `master` нет.

## Reviews

Internal: 2 раунда, BLOCKER 0 / IMPORTANT 2 (все исправлены), REVIEW_GREEN. External: Claude Code, 1 раунд, BLOCKER 0 / IMPORTANT 0, REVIEW_GREEN, 2 MINOR по доступности исправлены.

Follow-up: стрелки отклонения неденежных KPI унаследованы из Twig. Изменение трактовки требует отдельного решения.

## Owner decision

Ready: PR #3260 "feat(budget): React-интерфейс бюджета ОПиУ" — merge into master with automatic production deploy?
Reply: "merge and deploy #3260"
