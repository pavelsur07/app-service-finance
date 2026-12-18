# Stage 2. React-журнал документов ОПиУ

**Risk:** HIGH-LOCAL · **Base:** `8350f1ce4`

- Все три прежних маршрута отдают один Twig shell и React-остров `finance-documents`; удалены SSR списки и их JS удаления. Маршруты карточки, формы, выгрузки и HTML-действий сохранены.
- Фильтры и пагинация без перезагрузки, URL и Back/Forward, раскрытие операций, итоги и валюты, состояния загрузки/ошибки/пустой выборки, меню и модалки. Переиспользованы фильтры, Amount, Pagination, DropdownMenu, Modal и stickyTable; общая CSS шапки вынесена из marketplace stylesheet без дублирования.
- Права записи ограничивают действия интерфейса. Состояние активных вкладок атомарно сохраняется в Redis по хэшу сессии, пользователя и компании (TTL 14 дней), старый запрос не перезаписывает новый; прежнее состояние читается из PHP-сессии при отсутствии нового ключа.
- Иерархия проектов сохранена, выбранный архивный ЦФО отображается по имени.

## Проверки

- Модуль Finance (`php bin/phpunit -c phpunit.xml tests/Functional/Finance tests/Integration/Finance tests/Unit/Finance`) — 658 тестов, 4766 assertions.
- Регрессии API, session resume и write gate — 18 тестов, 107 assertions. Красные тесты иерархии проекта и гонки состояния подтверждены до исправления.
- Focused PHPStan и PHP CS Fixer (реальный `.php-cs-fixer.php`) — OK, 0 из 30 файлов. Первый Stage 1 CI code-style нашёл 3 файла (использовался другой focused config); исправлено.
- Twig CS + `lint:twig templates` — 452 файла, OK.
- Frontend `lint`, `test:unit` — 280 тестов / 25 файлов, `api:types:check`, `build` — OK. Хостовый Vitest не мог писать в root-owned `.vite-temp`; Docker-прогон OK. Новый entry — `documents_page` (около 33 KB JS без gzip, около 10 KB gzip, 0.54 KB CSS).
- Браузерный Puppeteer сценарий собранного острова с локальным HTTP fixture (8 проверок): URL, Back, пагинация без reload, дерево проектов, устаревшие ответы, рубли/валюты/возвраты/нет курса, удаление и восстановление, права просмотра, sticky на 1024/1440 и адаптивность 390, ошибка/повтор. API отдельно проверен функциональными тестами.

## Ревью

- Fresh internal: BLOCKER 0, IMPORTANT 2 (дерево проектов, гонка URL/session), MINOR 3 (sticky DS, архивный ЦФО, комментарий) — исправлены, regression/e2e зелёные. Дополнительный self-review фронтенда — 2 IMPORTANT (канонический URL и sticky CSS), исправлены до fresh review.
- External: Claude Code, 1 раунд `REVIEW_GREEN` (3983 строки); BLOCKER 0, IMPORTANT 0, MINOR 2 (не показывать «не найден» до загрузки справочников и подсказка пустой вкладки операций). Оба исправлены, unit и build повторены.
- Миграций и новых зависимостей нет.
