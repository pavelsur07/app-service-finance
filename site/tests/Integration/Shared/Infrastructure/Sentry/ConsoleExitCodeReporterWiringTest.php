<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Infrastructure\Sentry;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Связка в контейнере: подписчик консоли и процессор Monolog — один экземпляр,
 * процессор видит записи канала `console` (uncaught exception → critical).
 */
final class ConsoleExitCodeReporterWiringTest extends KernelTestCase
{
    public function testWarningAndExitOneGivesSingleError(): void
    {
        $records = $this->runCommand('app:test:warning-exit', static function (LoggerInterface $logger): int {
            $logger->warning('Bank unavailable, will retry.');

            return Command::FAILURE;
        });

        $errors = $this->errorsAbout('app:test:warning-exit', $records);
        self::assertCount(1, $errors);
        self::assertStringContainsString('exited with non-zero code without logging an error', $errors[0]);
    }

    public function testUncaughtExceptionIsNotReportedTwice(): void
    {
        $records = $this->runCommand('app:test:throws', static function (): int {
            throw new \RuntimeException('boom');
        });

        $errors = $this->errorsAbout('app:test:throws', $records);
        self::assertCount(1, $errors, 'Только critical от ConsoleErrorListener, без записи репортера.');
        self::assertStringNotContainsString('without logging an error', $errors[0]);
    }

    /**
     * @param \Closure(LoggerInterface): int $body
     *
     * @return list<\Monolog\LogRecord>
     */
    private function runCommand(string $name, \Closure $body): array
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $handler = $container->get(TestHandler::class);
        $handler->clear();
        $logger = $container->get(LoggerInterface::class);

        $command = new class($name, $body, $logger) extends Command {
            /** @param \Closure(LoggerInterface): int $body */
            public function __construct(string $name, private readonly \Closure $body, private readonly LoggerInterface $logger)
            {
                parent::__construct($name);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return ($this->body)($this->logger);
            }
        };

        $application = new Application($kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(true);
        $application->add($command);
        $application->run(new ArrayInput(['command' => $name]), new BufferedOutput());

        return array_values($handler->getRecords());
    }

    /**
     * @param list<\Monolog\LogRecord> $records
     *
     * @return list<string>
     */
    private function errorsAbout(string $name, array $records): array
    {
        $messages = [];
        foreach ($records as $record) {
            if ($record->level->isHigherThan(Level::Warning)
                && (str_contains($record->message, $name) || ($record->context['command'] ?? null) === $name || str_contains((string) json_encode($record->context), $name))) {
                $messages[] = $record->message;
            }
        }

        return $messages;
    }
}
