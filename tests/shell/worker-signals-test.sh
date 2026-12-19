#!/usr/bin/env bash
# Run against the production CLI image, without network, credentials or a queue.
set -euo pipefail
cd "$(dirname "$0")/../.."
runtime=$(sed -n '/^FROM php:.*-cli-alpine/,$p' site/docker/production/php-cli/Dockerfile)
grep -Eq 'docker-php-ext-install .*\bpcntl\b' <<<"$runtime" || { echo 'Missing runtime PCNTL'; exit 1; }
image=${1:?expected production CLI image}
for mode in idle busy; do
    docker run --rm -i --network none -e MODE="$mode" "$image" php <<'PHP'
<?php
declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

require 'vendor/autoload.php';
if (1 !== getmypid() || !extension_loaded('pcntl')) {
    exit(1);
}
$queue = new InMemoryTransport();
$events = new EventDispatcher();
$busy = 'busy' === getenv('MODE');
$stop = static function (): void {
    posix_kill(getmypid(), SIGTERM);
};
if ($busy) {
    $queue->send(new Envelope(new stdClass()));
    $queue->send(new Envelope(new stdClass()));
} else {
    $events->addListener(WorkerRunningEvent::class, $stop);
}
$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [$stop]]))]);
$command = new ConsumeMessagesCommand(new RoutableMessageBus(new ServiceLocator([]), $bus),
    new ServiceLocator(['test' => static fn () => $queue]), $events, receiverNames: ['test']);
$app = new Application();
$app->setAutoExit(false);
$app->addCommand($command);
$status = $app->run(new ArrayInput(['command' => 'messenger:consume', '--time-limit' => 5]));
if (0 !== $status || count($queue->getAcknowledged()) !== (int) $busy || $queue->getRejected()
    || $_SERVER['REQUEST_TIME_FLOAT'] + 4 < microtime(true)) {
    exit(1);
}
PHP
    echo "SIGTERM $mode OK"
done
