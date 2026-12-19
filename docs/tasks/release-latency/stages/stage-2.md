### Stage 2. Сборка релиза
HIGH-LOCAL, база 1caba2e6f. 2.1–2.2 выполнены. deploy.yml, release-bundle.py и тесты frontend-release и release-bundle.
Параллельная сборка кандидатов, сравнение с первым родителем, перенос digest только из проверенного manifest. Обновляем SHA и сохраняем полный manifest. Кандидаты больше не меняют latest. На границе недель UTC полная сборка обновляет базовые слои. Ручной dispatch сохраняет прежнюю проверку точного SHA.
RED — отсутствовали previous_images и независимый старт, затем тесты прошли. make test-frontend-auth-routing test-frontend-release test-deploy-workflow test-release-pipeline с PostgreSQL 15 — 66 тестов, 2 opt-in пропущены. После включения проверки CLI дополнительно 7 тестов frontend-release, разбор YAML и diff --check OK.
Ревью — порядок production и список gates сохранены, нет расширения прав. До merge путь push проверен локально со стабами, реальные замеры после deploy. Внешнее ревью при передаче.
