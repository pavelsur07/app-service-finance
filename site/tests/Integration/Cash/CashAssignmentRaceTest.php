<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash;

use App\Cash\Application\Transaction\ConfirmCashAssignmentAction;
use App\Cash\Application\Transaction\PrepareCashAssignmentAction;
use App\Cash\Facade\CashFacade;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\Process;

/** Два процесса доходят до блокировки компании, затем она снимается: дальше они идут наперегонки. */
final class CashAssignmentRaceTest extends PostgresResetTestCase
{
    private ControlStatement $statement;
    private Connection $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statement = ControlStatement::seed($this->em, self::getContainer()->get(CashFacade::class), 9821);
        $this->statement->import();
        $this->other = DriverManager::getConnection($this->connection->getParams());
    }

    protected function tearDown(): void
    {
        $this->other->close();
        parent::tearDown();
    }

    public function testDoubleClickWritesOnce(): void
    {
        $plan = $this->plan('ads', ['03', '04']);
        $command = ['confirm', $plan, Uuid::uuid7()->toString(), ['03', '04']];

        self::assertSame([['result' => 'done', 'count' => 2], ['result' => 'done', 'count' => 2]], $this->race($command, $command));
        self::assertSame([2, 2, 1], [$this->assigned('ads'), $this->audit(), $this->confirmed()]);
    }

    public function testOnePlanFromTwoTabsIsAppliedOnce(): void
    {
        $plan = $this->plan('ads', ['03', '04']);
        $results = $this->race(['confirm', $plan, Uuid::uuid7()->toString(), ['03', '04']], ['confirm', $plan, Uuid::uuid7()->toString(), ['03', '04']]);

        self::assertEqualsCanonicalizing(['done', 'conflict'], array_column($results, 'result'));
        self::assertSame([2, 2, 1], [$this->assigned('ads'), $this->audit(), $this->confirmed()]);
    }

    public function testOverlappingPlansNeverMix(): void
    {
        $results = $this->race(
            ['confirm', $this->plan('ads', ['03', '04']), Uuid::uuid7()->toString(), ['03', '04']],
            ['confirm', $this->plan('cloud', ['04', '05']), Uuid::uuid7()->toString(), ['04', '05']],
        );

        self::assertEqualsCanonicalizing(['done', 'conflict'], array_column($results, 'result'));
        self::assertSame([[$this->statement->id('04')]], array_values(array_filter(array_column($results, 'fields'))));
        self::assertEqualsCanonicalizing([2, 0], [$this->assigned('ads'), $this->assigned('cloud')]);
        self::assertSame([2, 1], [$this->audit(), $this->confirmed()]);
    }

    public function testUndoAndNewAssignmentKeepOneOrder(): void
    {
        $first = $this->plan('ads', ['03', '04']);
        (self::getContainer()->get(ConfirmCashAssignmentAction::class))($this->statement->company, $this->actor(), $first, Uuid::uuid7()->toString(), $this->ids(['03', '04']));
        [$undo, $confirm] = $this->race(['undo', $first, '', []], ['confirm', $this->plan('cloud', ['05']), Uuid::uuid7()->toString(), ['05']]);

        self::assertSame('done', $confirm['result']);
        self::assertSame(1, $this->assigned('cloud'));
        // Отмена успела первой — статья снята; не успела — пакет уже не последний и остаётся целым.
        self::assertSame('done' === $undo['result'] ? 0 : 2, $this->assigned('ads'));
    }

    public function testDoubleUndoWritesOnce(): void
    {
        $plan = $this->plan('ads', ['03', '04']);
        (self::getContainer()->get(ConfirmCashAssignmentAction::class))($this->statement->company, $this->actor(), $plan, Uuid::uuid7()->toString(), $this->ids(['03', '04']));

        self::assertSame(['done', 'done'], array_column($this->race(['undo', $plan, '', []], ['undo', $plan, '', []]), 'result'));
        self::assertSame([0, 4], [$this->assigned('ads'), $this->audit()]);
    }

    /**
     * @param array{string, string, string, list<string>} ...$commands
     *
     * @return list<array{result: string, count?: int, fields?: list<string>}>
     */
    private function race(array ...$commands): array
    {
        $name = 'cash_assign_'.substr(Uuid::uuid7()->toString(), 0, 18);
        $processes = [];
        $this->other->beginTransaction();
        try {
            $this->other->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['cash_category_review', $this->statement->company->getId()]);
            foreach ($commands as [$operation, $batch, $key, $lines]) {
                $process = new Process([\PHP_BINARY, 'tests/Fixtures/Cash/assignment-race.php'], (string) self::getContainer()->getParameter('kernel.project_dir'), [
                    'RACE_NAME' => $name, 'RACE_COMPANY' => $this->statement->company->getId(), 'RACE_ACTOR' => $this->actor(),
                    'RACE_OPERATION' => $operation, 'RACE_BATCH' => $batch, 'RACE_KEY' => $key, 'RACE_IDS' => implode(',', $this->ids($lines)),
                ], null, 90);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 60;
            while (\count($commands) !== (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock'", [$name])) {
                self::assertLessThan($deadline, microtime(true), 'Процессы не дошли до блокировки: '.implode("\n", array_map(static fn (Process $p): string => $p->getOutput().$p->getErrorOutput(), $processes)));
                usleep(20000);
            }
        } finally {
            $this->other->rollBack();
        }

        return array_map(static function (Process $process): array {
            self::assertSame(0, $process->wait(), $process->getOutput().$process->getErrorOutput());

            /** @var array{result: string, count?: int, fields?: list<string>} $result */
            $result = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

            return $result;
        }, $processes);
    }

    /** @param list<string> $lines */
    private function plan(string $category, array $lines): string
    {
        return (self::getContainer()->get(PrepareCashAssignmentAction::class))($this->statement->company, $this->actor(), (string) $this->statement->categories[$category]->getId(), $this->ids($lines))['id'];
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function ids(array $lines): array
    {
        return array_map($this->statement->id(...), $lines);
    }

    private function actor(): string
    {
        return (string) $this->statement->owner->getId();
    }

    private function assigned(string $category): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cash_transaction_split WHERE cashflow_category_id = ?', [$this->statement->categories[$category]->getId()]);
    }

    /** Записи истории о статье: по одной на операцию за назначение и за отмену. */
    private function audit(): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE company_id = ? AND (diff::jsonb -> 'splits') IS NOT NULL", [$this->statement->company->getId()]);
    }

    private function confirmed(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cash_assignment_batch WHERE confirmed_at IS NOT NULL');
    }
}
