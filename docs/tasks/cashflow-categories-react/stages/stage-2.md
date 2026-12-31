# Stage 2 — React

- Остров `cashflow-categories` обслуживает все страницы раздела: список, форма, загрузка, эталон (`data-page`).
- Удалены HTML POST-контроллеры, пять Twig-страниц и Stimulus `cashflow_category_flow_kind`; адреса страниц прежние.
- Vitest — `categoryForm.test.ts`; браузер — `tests/e2e/cashflow-categories-island.e2e.cjs` (19 проверок, 1440 и 390 px).
