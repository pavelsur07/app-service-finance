# Stage 1
База 8250ecc0d. useResource.currentData и общая коррекция страницы в Cash, Deals, OneC. Добавлена проверка задержки ответа в Puppeteer.
Vitest shared, cash, deals, onec — 351/351. tsc, ESLint изменённых TS, node --check прошли.
Chromium в Docker, настоящий остров с синтетическими ответами 180 и 8 строк — на старом виджете Back потерял page=3, на новом сохранил. Полный сценарий с авторизацией не запускался.
Внутренняя проверка — 0 BLOCKER, 0 IMPORTANT. Условия пустоты, история, фильтры и API сохранены. Внешнее ревью при сдаче.
