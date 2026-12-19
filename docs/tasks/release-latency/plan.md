# Ускорение релиза
Владелец подтвердил PCNTL и изменение CI/CD. Без миграций, изменения таймаутов и снятия проверок.
Baseline fac785606. python3 -B tests/shell/{release-bundle,frontend-release,release-workflow}-test.py по отдельности — 12+6+15 OK. bash tests/shell/deploy-workflow-test.sh OK. В трёх релизах пересоздание sync и ads заняло суммарно 181 с.
## Stage 1. Завершение Messenger
HIGH-LOCAL, stage_base_commit fac785606. 1.1 Проверить PCNTL и SIGTERM. 1.2 Добавить расширение в runtime и проверить образ. Приёмка — выход в простое и завершение текущего сообщения, порядок sync до FPM сохранён. Review — PID 1 и обработка сигналов.
## Stage 2. Сборка и повторное использование
HIGH-LOCAL. 2.1 Тесты доверия и зависимостей. 2.2 Запускать сборку сразу после changes, брать неизменившиеся образы только из проверенного master-релиза. Приёмка — промах ведёт к сборке, обязательные gates, smoke и полный manifest сохранены. Проверки — shell release, локальная приёмка и ревью границ доверия. После релиза сравнить длительность с 12 минутами на master.
Stage 2 stage_base_commit 1caba2e6f
