### Stage 1. Завершение Messenger
HIGH-LOCAL, база fac785606. 1.1–1.2 выполнены. Изменён только runtime site/docker/production/php-cli/Dockerfile, добавлен tests/shell/worker-signals-test.sh.
Baseline из плана, красный тест Missing runtime PCNTL. Базовый php:8.4.27-cli-alpine вернул false для extension_loaded. Docker build и bash tests/shell/worker-signals-test.sh vf-release:signals прошли. Symfony consume как PID 1 вышел в обоих случаях быстрее 4 с, подтвердил ровно одно сообщение при двух в очереди. deploy-workflow-test.sh и bash -n OK.
Ревью — порядок и таймауты сохранены, замечаний нет. Внешнее ревью при передаче. Длительные обработчики по-прежнему ограничены stop_grace_period.
