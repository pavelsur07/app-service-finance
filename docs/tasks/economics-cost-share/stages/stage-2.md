# Stage 2 — таблица
База 0a35a8256, MEDIUM. Обновлены schema.d.ts, columns, SkuTable, format и тест.
Vitest до изменения 1 красный из 30. После изменения 648 зелёных, lint, typecheck, api:types:check и build успешны (Vite --configLoader runner, выход /tmp/sku-dist, предупреждение ux-turbo). В Chromium Playwright изолированная SkuTable с тестовой группой, нераспределённым и итогом показала «40,00 %», «—», «43,33 %», клик передал costPriceSoldPct. Полная страница с авторизацией вручную не проверялась.
Внутреннее ревью 0 BLOCKER, 0 IMPORTANT. Обе группировки используют Cells, загрузка, ошибки и скрытие прежние. Далее handoff и внешнее ревью.
