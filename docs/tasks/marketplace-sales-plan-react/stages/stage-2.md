# Stage 2 — остров «РнП»

- Риск: MEDIUM. База: `c92dabd64`.
- Сделано: модуль `assets/react/modules/marketplace-sales-plan` (`shared` + `features/report`), entry
  `marketplace_sales_plan_page`, оболочка `templates/marketplace_sales_plan/index.html.twig`; контроллер
  страницы отдаёт только пропсы, `?format=xlsx` перенаправляет на экспорт API.
- Общее вынесено, а не скопировано: `shared/ui/useStickyTable`, `shared/lib/queryList` (из «Экономики SKU»).
- Проверки: typecheck и eslint без ошибок; vitest модулей `marketplace-sales-plan` и `marketplace-economics` — 53 теста;
  PHPUnit модуля + `ModuleAccessTest` — 135 тестов, 640 утверждений; PHPStan модуля — 0; CS — чисто.
- Тесты оболочки написаны вместе с кодом, отдельного красного прогона не было.
- Осталось: просмотр в браузере — на handoff.
