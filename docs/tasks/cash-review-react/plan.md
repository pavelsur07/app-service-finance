# «Проверка статей ДДС» на React

База — `origin/master` на момент ветки. Правила проверки, закрытия месяца, блокировки и версии не меняются.

## Чек-лист приёмки
- [ ] `/finance/cash-transactions/review` — страница `review` острова `cash-operations-pages`; Twig-страница, HTML POST и `cash_category_review.js` удалены.
- [ ] Вердикт по операции и группе, подсказка, отмена, закрытие месяца, порог, ИИ-перепроверка работают через `/api/cash/category-review`.
- [ ] Решения можно ставить подряд: уходят по одному, строка остаётся на месте до конца страницы, фокус переходит к следующей.
- [ ] Отказ показан у строки, строка перечитана; сбой одного решения не теряет остальные.
- [ ] Чужая операция — 404, без прав и без токена — 403, устаревшая версия — 422.
- [ ] Сценарии `CashCategoryReviewControllerTest` и старого e2e сохранены.

## Stage 1 — JSON API (HIGH-LOCAL: статьи операций)
GET страницы и строки, POST verdicts/undo/close/ai-check, PUT materiality; один ответ `CashCategoryReviewResponse`.
Проверки: функциональные тесты API, `tests/Integration/Cash/Review`, PHPStan.

## Stage 2 — страница на React
Экран, очередь решений, vitest, e2e (1440 и 390 px), удаление Twig, документация.
