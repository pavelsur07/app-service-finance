<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Sentry;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Ненулевой exit консольной команды без записанного `error` — одна ошибка в GlitchTip.
 *
 * Раньше это делал supercronic: он читал `SENTRY_DSN` и слал каждый упавший крон
 * одной общей карточкой «error running command: exit status 1», в том числе поверх
 * ошибки, которую команда уже записала сама. Теперь scheduler `SENTRY_DSN` не видит
 * (`docker-compose.prod.yml`), а сигнал «exit 1» сохраняется здесь: только когда
 * команда ничего не записала уровнем `error` и выше (например, `warning` + exit 1
 * при недоступном внешнем сервисе), и с именем команды в тексте — GlitchTip
 * группирует события по тексту, получается карточка на команду.
 *
 * Что `error` уже был, отмечает процессор Monolog {@see ConsoleErrorLogFlag} —
 * он видит записи всех каналов.
 * Вложенный запуск команды учитывается только внешним.
 *
 * Фатал PHP (OOM и т.п.) до TERMINATE не доходит, а его critical отбрасывает
 * `ignore_exceptions` (FatalError): такой обрыв ловит shutdown-функция — `error`
 * без исключения в контексте. SIGKILL не ловится ничем внутри процесса.
 */
final class ConsoleExitCodeReporter implements EventSubscriberInterface
{
    private int $depth = 0;
    private ?string $commandName = null;
    private bool $shutdownRegistered = false;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ConsoleErrorLogFlag $errorLog,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => 'onCommand',
            ConsoleEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        if (0 === $this->depth++) {
            $this->errorLog->reset();
            $this->commandName = $event->getCommand()?->getName() ?? 'unknown';
        }

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function([$this, 'onShutdown']);
        }
    }

    /**
     * Процесс завершается, а команда так и не дошла до TERMINATE.
     */
    public function onShutdown(): void
    {
        if (0 === $this->depth) {
            return;
        }
        $this->depth = 0;

        $name = $this->commandName ?? 'unknown';
        $lastError = error_get_last();

        $this->logger->error(sprintf('Console command "%s" terminated abnormally.', $name), [
            'command' => $name,
            'php_error_type' => $lastError['type'] ?? null,
            'php_error' => null !== $lastError ? mb_substr($lastError['message'], 0, 300) : null,
        ]);
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $this->depth = max(0, $this->depth - 1);
        if (0 !== $this->depth || 0 === $event->getExitCode() || $this->errorLog->errorLogged()) {
            return;
        }

        $name = $event->getCommand()?->getName() ?? 'unknown';

        $this->logger->error(sprintf('Console command "%s" exited with non-zero code without logging an error.', $name), [
            'command' => $name,
            'exit_code' => $event->getExitCode(),
        ]);
    }
}
