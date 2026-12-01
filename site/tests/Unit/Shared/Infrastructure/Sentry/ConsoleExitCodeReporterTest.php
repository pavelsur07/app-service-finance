<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Sentry;

use App\Shared\Infrastructure\Sentry\ConsoleErrorLogFlag;
use App\Shared\Infrastructure\Sentry\ConsoleExitCodeReporter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class ConsoleExitCodeReporterTest extends TestCase
{
    private TestHandler $records;
    private ConsoleExitCodeReporter $reporter;
    private ConsoleErrorLogFlag $errorLog;

    protected function setUp(): void
    {
        $this->records = new TestHandler();
        $this->errorLog = new ConsoleErrorLogFlag();
        $this->reporter = new ConsoleExitCodeReporter(new Logger('test', [$this->records]), $this->errorLog);
    }

    /**
     * @return list<array{level: string, message: string, context: array<mixed>}>
     */
    private function logged(): array
    {
        return array_values(array_map(
            static fn (LogRecord $record): array => ['level' => strtolower($record->level->getName()), 'message' => $record->message, 'context' => $record->context],
            $this->records->getRecords(),
        ));
    }

    public function testNonZeroExitWithoutErrorLogIsReportedOncePerCommandName(): void
    {
        $this->runCommand('app:alfa:consents-sync', 1, [Level::Warning]);

        self::assertCount(1, $this->logged());
        self::assertSame('error', $this->logged()[0]['level']);
        self::assertStringContainsString('app:alfa:consents-sync', $this->logged()[0]['message'], 'Имя команды в тексте: GlitchTip группирует по нему, по карточке на команду.');
        self::assertSame(['command' => 'app:alfa:consents-sync', 'exit_code' => 1], $this->logged()[0]['context']);
    }

    public function testNonZeroExitAfterErrorLogIsNotReportedAgain(): void
    {
        $this->runCommand('app:directories:integrity-check', 1, [Level::Info, Level::Error]);

        self::assertSame([], $this->logged());
    }

    public function testCriticalFromUncaughtExceptionCountsAsLoggedError(): void
    {
        $this->runCommand('app:marketplace-ads:reconcile', 1, [Level::Critical]);

        self::assertSame([], $this->logged());
    }

    public function testZeroExitIsNeverReported(): void
    {
        $this->runCommand('app:noop', 0, [Level::Warning]);

        self::assertSame([], $this->logged());
    }

    public function testErrorOfPreviousCommandDoesNotMaskNextCommand(): void
    {
        $this->runCommand('app:first', 1, [Level::Error]);
        $this->runCommand('app:second', 1, []);

        self::assertCount(1, $this->logged());
        self::assertStringContainsString('app:second', $this->logged()[0]['message']);
    }

    public function testNestedCommandIsReportedOnlyByOutermostRun(): void
    {
        $outer = new Command('app:outer');
        $inner = new Command('app:inner');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->reporter->onCommand(new ConsoleCommandEvent($outer, $input, $output));
        $this->reporter->onCommand(new ConsoleCommandEvent($inner, $input, $output));
        $this->reporter->onTerminate(new ConsoleTerminateEvent($inner, $input, $output, 1));
        $this->reporter->onTerminate(new ConsoleTerminateEvent($outer, $input, $output, 1));

        self::assertCount(1, $this->logged());
        self::assertStringContainsString('app:outer', $this->logged()[0]['message']);
    }

    public function testCommandKilledByFatalErrorIsReportedOnShutdown(): void
    {
        $command = new Command('app:ozon-accrual:daily-maintenance');
        $this->reporter->onCommand(new ConsoleCommandEvent($command, new ArrayInput([]), new NullOutput()));
        // Фатал PHP: critical от ErrorHandler отбрасывает ignore_exceptions (FatalError),
        // TERMINATE не наступает — сигнал даёт только shutdown.
        ($this->errorLog)(new LogRecord(new \DateTimeImmutable(), 'php', Level::Critical, 'Allowed memory size exhausted'));

        $this->reporter->onShutdown();

        self::assertCount(1, $this->logged());
        self::assertSame('error', $this->logged()[0]['level']);
        self::assertStringContainsString('app:ozon-accrual:daily-maintenance', $this->logged()[0]['message']);
        self::assertStringContainsString('terminated abnormally', $this->logged()[0]['message']);
        self::assertSame('app:ozon-accrual:daily-maintenance', $this->logged()[0]['context']['command']);
    }

    public function testShutdownAfterNormalTerminationReportsNothing(): void
    {
        $this->runCommand('app:ok', 0, []);

        $this->reporter->onShutdown();

        self::assertSame([], $this->logged());
    }

    public function testAbnormalTerminationIsReportedOnlyOnce(): void
    {
        $this->reporter->onCommand(new ConsoleCommandEvent(new Command('app:once'), new ArrayInput([]), new NullOutput()));

        $this->reporter->onShutdown();
        $this->reporter->onShutdown();

        self::assertCount(1, $this->logged());
    }

    /**
     * @param list<Level> $levels
     */
    private function runCommand(string $name, int $exitCode, array $levels): void
    {
        $command = new Command($name);
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->reporter->onCommand(new ConsoleCommandEvent($command, $input, $output));
        foreach ($levels as $level) {
            ($this->errorLog)(new LogRecord(new \DateTimeImmutable(), 'app', $level, 'x'));
        }
        $this->reporter->onTerminate(new ConsoleTerminateEvent($command, $input, $output, $exitCode));
    }
}
