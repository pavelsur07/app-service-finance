### Stage 2: React-остров и меню — DONE

**Risk:** MEDIUM · **Stage base commit:** `39e0fddaf` · **Work items:** 2.1–2.3

- Vite entry `marketplace_funnel_page` (11,2 КБ), точка монтирования `[data-island="marketplace-funnel"]`; нового CSS нет.
- Twig-таблица удалена; `?format=xlsx` ведёт на API экспорта.
- Пункт «Unit-экономика» убран; `marketplace_analytics_*` подсвечивают «Экономику SKU».
- Smoke в браузере с подставленным API: 1440, 1200, 390 px; сортировка, источник, страницы, «Назад», пусто, 422, 500.
