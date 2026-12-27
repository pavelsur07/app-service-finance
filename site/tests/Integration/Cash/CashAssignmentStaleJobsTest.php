<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash;

use App\Cash\Application\AutoRule\EnqueueCashAutoRulesAction;
use App\Cash\Application\AutoRule\PreviewCashAutoRuleRunAction;
use App\Cash\Application\DTO\CashAutoRuleRunFilter;
use App\Cash\Application\Service\AiCategorization\CashCategorySuggestionApplier;
use App\Cash\Application\Transaction\ConfirmCashAssignmentAction;
use App\Cash\Application\Transaction\PrepareCashAssignmentAction;
use App\Cash\Application\Transaction\UndoCashAssignmentAction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashCategorySuggestionStatus;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Facade\CashFacade;
use App\Cash\Infrastructure\Query\CashAssignmentBatchStore;
use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\ApplyCashAutoRuleRunItem;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Cash\Message\EnqueueCashAutoRuleRun;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Cash\MessageHandler\EnqueueAutoRulesForRangeHandler;
use App\Cash\MessageHandler\EnqueueCashAutoRuleRunHandler;
use App\Company\Entity\Company;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Задание, поставленное до отмены назначения, не возвращает статью, которую человек снял. */
final class CashAssignmentStaleJobsTest extends PostgresResetTestCase
{
    private ControlStatement $statement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statement = ControlStatement::seed($this->em, self::getContainer()->get(CashFacade::class), 9831);
        $this->statement->import();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $this->statement->company, 'Склад', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $this->statement->categories['rent']);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'склад'));
        $this->em->persist($rule);
        $this->em->flush();
    }

    public function testRuleQueuedBeforeUndoDoesNotAssignAgain(): void
    {
        $this->assignAndUndo('09');

        $this->applyRules('09', '-1 minute');

        self::assertNull($this->category('09'));
    }

    public function testRuleQueuedAfterUndoWorks(): void
    {
        $this->assignAndUndo('09');

        $this->applyRules('09', '+1 minute');

        self::assertSame((string) $this->statement->categories['rent']->getId(), $this->category('09'));
    }

    /** Диапазон дня из импорта ждал в очереди, пока человек назначал и отменял: разворачивание не делает его новым. */
    public function testRangeQueuedBeforeUndoDoesNotAssignAgain(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $ranges = array_values(array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()), static fn (object $message): bool => $message instanceof EnqueueAutoRulesForRange));
        self::assertNotSame([], $ranges, 'Импорт ставит диапазон дня.');
        $this->assignAndUndo('09');
        // undone_at хранится с точностью до секунды.
        sleep(2);

        $this->expandAndApply($ranges[0], '09');

        self::assertNull($this->category('09'));
    }

    /** Сообщение без времени стояло в очереди при выкладке: когда оно возникло, неизвестно, поэтому прав человек. */
    public function testLegacyRangeWithoutTimeDoesNotAssignAgain(): void
    {
        $this->assignAndUndo('09');
        sleep(2);
        $companyId = (string) $this->statement->company->getId();
        $range = unserialize(\sprintf('O:41:"App\Cash\Message\EnqueueAutoRulesForRange":4:{s:9:"companyId";s:36:"%s";s:4:"from";N;s:2:"to";N;s:15:"moneyAccountIds";N;}', $companyId));
        self::assertInstanceOf(EnqueueAutoRulesForRange::class, $range);

        $this->expandAndApply($range, '09');

        self::assertNull($this->category('09'));
    }

    /** TIMESTAMP(0) округляет: без усечения отмена и запуск во второй половине секунды попадали бы в следующую. */
    public function testMomentsAreStoredWithoutRoundingUp(): void
    {
        $companyId = (string) $this->statement->company->getId();
        $today = new \DateTimeImmutable('today');
        $run = (self::getContainer()->get(PreviewCashAutoRuleRunAction::class))($this->company(), $this->actor(), new CashAutoRuleRunFilter($today, $today, CashTransactionAutoRuleApplyMode::SAFE, []));
        $batch = (self::getContainer()->get(PrepareCashAssignmentAction::class))($this->company(), $this->actor(), (string) $this->statement->categories['ads']->getId(), [$this->statement->id('03')])['id'];
        usleep((int) (1_600_000 - 1_000_000 * fmod((float) $this->connection->fetchOne('SELECT extract(epoch FROM clock_timestamp())'), 1.0)));

        self::getContainer()->get(CashAssignmentBatchStore::class)->undo($companyId, $batch);
        self::getContainer()->get(EnqueueCashAutoRulesAction::class)->confirm($companyId, $this->actor(), $run, false);

        self::assertSame(['1', '1'], array_map(strval(...), $this->connection->fetchNumeric('SELECT (b.undone_at <= clock_timestamp())::int, (r.confirmed_at <= clock_timestamp())::int FROM cash_assignment_batch b, cash_auto_rule_run r WHERE b.id = ? AND r.id = ?', [$batch, $run]) ?: []));
    }

    public function testRunConfirmedBeforeUndoSkipsTheOperation(): void
    {
        $companyId = (string) $this->statement->company->getId();
        $today = new \DateTimeImmutable('today');
        $run = (self::getContainer()->get(PreviewCashAutoRuleRunAction::class))($this->company(), $this->actor(), new CashAutoRuleRunFilter($today, $today, CashTransactionAutoRuleApplyMode::SAFE, []));
        self::getContainer()->get(EnqueueCashAutoRulesAction::class)->confirm($companyId, $this->actor(), $run, false);
        self::getContainer()->get(EnqueueCashAutoRuleRunHandler::class)(new EnqueueCashAutoRuleRun($companyId, $run));
        $this->assignAndUndo('09');

        self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class)->applyRunItem(new ApplyCashAutoRuleRunItem($companyId, $run, $this->statement->id('09')));

        self::assertNull($this->category('09'));
        self::assertSame(1, self::getContainer()->get(CashAutoRuleRunStore::class)->counts($companyId, $run)['stale'] ?? 0);
    }

    /** ИИ отобрал подсказку, а человек назначил и отменил статью до её применения. */
    public function testAiSuggestionSelectedBeforeUndoIsNotAutoApplied(): void
    {
        $this->statement->suggest('03', 'ads');
        $this->em->flush();
        $companyId = (string) $this->statement->company->getId();
        $suggestion = (string) $this->connection->fetchOne('SELECT id FROM cash_category_suggestion WHERE company_id = ?', [$companyId]);
        $this->assignAndUndo('03');
        $applier = self::getContainer()->get(CashCategorySuggestionApplier::class);

        self::assertNull($this->em->wrapInTransaction(fn () => $applier->apply($companyId, $suggestion, null, new \DateTimeImmutable())));
        self::assertNull($this->category('03'));
        self::assertSame(CashCategorySuggestionStatus::SUGGESTED->value, $this->connection->fetchOne('SELECT status FROM cash_category_suggestion WHERE id = ?', [$suggestion]));

        // Человек подсказку принять может.
        $this->em->wrapInTransaction(fn () => $applier->apply($companyId, $suggestion, $this->actor(), new \DateTimeImmutable()));
        self::assertSame((string) $this->statement->categories['ads']->getId(), $this->category('03'));
    }

    private function assignAndUndo(string $line): void
    {
        $ids = [$this->statement->id($line)];
        $plan = (self::getContainer()->get(PrepareCashAssignmentAction::class))($this->company(), $this->actor(), (string) $this->statement->categories['cloud']->getId(), $ids)['id'];
        (self::getContainer()->get(ConfirmCashAssignmentAction::class))($this->company(), $this->actor(), $plan, Uuid::uuid7()->toString(), $ids);
        self::assertTrue((self::getContainer()->get(UndoCashAssignmentAction::class))($this->company(), $this->actor(), $plan)['undone']);
        self::assertNull($this->category($line));
    }

    private function expandAndApply(EnqueueAutoRulesForRange $range, string $line): void
    {
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();
        self::getContainer()->get(EnqueueAutoRulesForRangeHandler::class)($range);
        $jobs = array_values(array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()), fn (object $message): bool => $message instanceof ApplyAutoRulesForTransaction && $message->transactionId === $this->statement->id($line)));
        self::assertCount(1, $jobs);
        self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class)($jobs[0]);
    }

    private function applyRules(string $line, string $queuedAt): void
    {
        self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class)(new ApplyAutoRulesForTransaction(
            $this->statement->id($line), (string) $this->statement->company->getId(), new \DateTimeImmutable($queuedAt),
        ));
    }

    private function category(string $line): ?string
    {
        $id = $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$this->statement->id($line)]);

        return \is_string($id) ? $id : null;
    }

    private function actor(): string
    {
        return (string) $this->statement->owner->getId();
    }

    private function company(): Company
    {
        return $this->em->find(Company::class, $this->statement->company->getId()) ?? throw new \LogicException('Нет компании.');
    }
}
