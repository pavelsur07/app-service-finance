Phase 0. База 6e38edd44. Следующий шаг — baseline Cash и React.
1.1. Baseline 14/45, React 22 OK. PaymentTimelineTest красный, нет сервиса. Далее пакетный прогноз.
1.2–1.3. Общий проектор, GET и OpenAPI. Красный GET 404 → 3 теста/17 проверок OK. Исправлен nullable id теста по PHPStan.
Stage 1 завершён. Cash 1658/9194, CS, PHPStan OK. Далее 2.1.
Stage 2. База b1dbe0861. DoD plan.md §2, дополнительно старая форма и отказ отмены устаревшей версии.
2.1. Версия плана, ключ серии, история. Миграция 20261220070000 на app_test, SchemaInSync 1/1 OK, без backfill. Тесты изменений красные.
2.2–2.3. Прошли 5 тестов/39 проверок включая preview, повторы, отмену, 403/404. Старые Actions 9/25, материализация 2/20. Репозиторий Company заменён фасадом по PHPat.
Stage 2 завершён. Cash и статика OK, Claude REVIEW_GREEN. Далее 3.1.
