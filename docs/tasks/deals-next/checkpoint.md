Stage 1, база dd6fc8d63. Baseline Docker PHP 8.4 PHPUnit Unit/Deals 17/17, vitest --configLoader runner 33/33. Host PHP 8.3 несовместим, .vite-temp недоступен. Далее 1.1.
1.1 up/down/up на test, 13 тестов типов и проведения прошли. Далее API.
1.2–1.3 API и реестр. 194 теста, после переноса границы в Action 6 целевых, PHPStan и CS. Ревью Stage 1.
Stage 1 завершён. Далее 2.1, критерии в plan.md.
Stage 2, база 99ce1237e. Приёмка §2–3 TASK.
2.1 фильтры URL 7 тестов. Далее 2.2 форма, ошибка старой реализации воспроизведена в Vitest.
2.2 PHPUnit 196, Vitest 37, Twig 432, tsc, lint, build, PHPStan, Playwright 7 ширин. После исправления overflow 1280. Ревью.
Stage 2 завершён. Далее 3.1.
Stage 3 база ec78b4280. Приёмка §4–5 TASK. HIGH-LOCAL из-за снятия category и счётчиков API.
3.1 Фильтры и счётчики API, снятие category после rg, PHPUnit 199. Далее 3.2 форма типа.
3.2 Транслит, подсказки, форма вида и права. 39 Vitest, Twig 430. Сверка 390 — увеличена минимальная ширина названия и убран перенос кода. Ревью.
Stage 3 завершён, handoff. Запускается make site-accept, затем независимое ревью и handoff.md.
