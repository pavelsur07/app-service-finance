<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Facade;

use App\Cash\Application\DTO\PaymentIntake\CreateMcpCashDraft;
use App\Cash\Application\PaymentIntake\PaymentIntakeAction;
use App\Cash\Command\RecoverPaymentIntakeCommand;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\McpCashDraftException;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class McpCashDraftTest extends IntegrationTestCase
{
    public function testAllocationGroupCannotBeConfirmedFromDraft(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Группа');
        $center = new FinancialResponsibilityCenter($companyId, 'SALE', 'Продажи');
        foreach ([$project, $center, new FinancialResponsibilityCenterProject($companyId, $project, $center), (new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $draft = self::getContainer()->get(CashFacade::class)->createMcpCashDraft($this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId));
        $intake = self::getContainer()->get(PaymentIntakeAction::class);
        $items = $intake->getMcpDraft($companyId, $actorId, $draft->draftId)->items;
        $items[0]['project_id'] = $project->getId();
        $items[0]['cfo_id'] = $center->getId();
        $this->connection->update('cash_payment_intake_draft', ['items' => json_encode($items, \JSON_THROW_ON_ERROR)], ['id' => $draft->draftId]);
        $this->em->clear();
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('конкретный проект');
        $intake->confirmMcp($companyId, $actorId, $draft->draftId, 1, true);
    }

    public function testReplayAndConfirmationPreserveProvenanceAndCashEffect(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $connectionId = Uuid::uuid7()->toString();
        $cash = self::getContainer()->get(CashFacade::class);
        $intake = self::getContainer()->get(PaymentIntakeAction::class);
        $balanceBefore = $this->connection->fetchOne('SELECT current_balance FROM money_account WHERE id = ?', [$accountId]);
        $draft = $cash->createMcpCashDraft($this->input($companyId, $actorId, $connectionId, $accountId));
        self::assertSame('awaiting_confirmation', $draft->status);
        self::assertSame($draft->draftId, $cash->createMcpCashDraft($this->input($companyId, $actorId, $connectionId, $accountId, currency: 'RUB'))->draftId);
        self::assertSame(0, $this->countFacts($companyId));
        self::assertSame($balanceBefore, $this->connection->fetchOne('SELECT current_balance FROM money_account WHERE id = ?', [$accountId]));
        self::assertSame([$draft->draftId], array_column($intake->listMcpDrafts($companyId, $actorId, null, false), 'id'));
        $stored = $intake->getMcpDraft($companyId, $actorId, $draft->draftId);
        self::assertSame('payment-42', $stored->mcpExternalId);
        self::assertFalse($stored->items[0]['paid_confirmed']);

        try {
            $intake->confirmMcp($companyId, $actorId, $draft->draftId, $stored->revision, false);
            self::fail('Confirmation requires an explicit acknowledgement.');
        } catch (\DomainException $exception) {
            self::assertSame('Подтвердите факт оплаты.', $exception->getMessage());
        }
        self::assertSame(0, $this->countFacts($companyId));
        $result = $intake->confirmMcp($companyId, $actorId, $draft->draftId, $stored->revision, true);
        self::assertSame($result->transactionIds, $intake->confirmMcp($companyId, $actorId, $draft->draftId, $stored->revision, true)->transactionIds);
        self::assertSame(1, $this->countFacts($companyId));
        self::assertSame('3750.00', $this->connection->fetchOne('SELECT current_balance FROM money_account WHERE id = ?', [$accountId]));
        self::assertSame([
            'amount' => '1250.00',
            'import_source' => 'mcp',
            'external_id' => $draft->draftId.'/'.$stored->items[0]['id'],
        ], $this->connection->fetchAssociative('SELECT amount, import_source, external_id FROM cash_transaction WHERE id = ?', [$result->transactionIds[0]]));
        self::assertSame('confirmed', $cash->createMcpCashDraft($this->input($companyId, $actorId, $connectionId, $accountId))->status);
        self::assertNotNull($intake->getMcpDraft($companyId, $actorId, $draft->draftId)->confirmedAt);
    }

    /** Событие после commit подтверждения не дошло — cron-команда переотправляет его без повторной записи ДДС. */
    public function testRecoverCommandRedeliversLostConfirmationEvent(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $intake = self::getContainer()->get(PaymentIntakeAction::class);
        $draft = self::getContainer()->get(CashFacade::class)->createMcpCashDraft($this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId));
        $stored = $intake->getMcpDraft($companyId, $actorId, $draft->draftId);
        $intake->confirmMcp($companyId, $actorId, $draft->draftId, $stored->revision, true);
        $this->connection->executeStatement('UPDATE cash_payment_intake_draft SET cash_event_pending = true WHERE id = ?', [$draft->draftId]);
        $events = new \ArrayObject();
        self::getContainer()->get('event_dispatcher')->addListener(CashTransactionsChanged::class, static function () use ($events): void {
            $events->append(1);
        });

        $tester = new CommandTester(self::getContainer()->get(RecoverPaymentIntakeCommand::class));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertCount(1, $events);
        self::assertFalse((bool) $this->connection->fetchOne('SELECT cash_event_pending FROM cash_payment_intake_draft WHERE id = ?', [$draft->draftId]));
        self::assertSame(1, $this->countFacts($companyId));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertCount(1, $events, 'Повтор без залипших событий ничего не отправляет.');
    }

    /** Сбой отправки: флаг остаётся для следующего запуска, команда сообщает один агрегированный ERROR и exit 1. */
    public function testRecoverCommandFailureKeepsEventPendingAndReportsOnce(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $intake = self::getContainer()->get(PaymentIntakeAction::class);
        $draft = self::getContainer()->get(CashFacade::class)->createMcpCashDraft($this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId));
        $intake->confirmMcp($companyId, $actorId, $draft->draftId, $intake->getMcpDraft($companyId, $actorId, $draft->draftId)->revision, true);
        $this->connection->executeStatement('UPDATE cash_payment_intake_draft SET cash_event_pending = true WHERE id = ?', [$draft->draftId]);
        self::getContainer()->get('event_dispatcher')->addListener(CashTransactionsChanged::class, static function (): void {
            throw new \RuntimeException('transport down');
        });
        $logs = new TestHandler();
        $command = new RecoverPaymentIntakeCommand($intake, self::getContainer()->get(EntityManagerInterface::class), new Logger('test', [$logs]));

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertTrue((bool) $this->connection->fetchOne('SELECT cash_event_pending FROM cash_payment_intake_draft WHERE id = ?', [$draft->draftId]));
        self::assertCount(1, array_filter($logs->getRecords(), static fn ($record): bool => Level::Error === $record->level));
        self::assertTrue($logs->hasErrorThatContains('cash event recovery failed'));
    }

    public function testConflictingReplayLeavesOriginalDraftAndNoFact(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $connectionId = Uuid::uuid7()->toString();
        $cash = self::getContainer()->get(CashFacade::class);
        $draft = $cash->createMcpCashDraft($this->input($companyId, $actorId, $connectionId, $accountId));
        self::assertNotSame($draft->draftId, $cash->createMcpCashDraft($this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId))->draftId);
        try {
            $cash->createMcpCashDraft($this->input($companyId, $actorId, $connectionId, $accountId, amount: '1251.00'));
            self::fail('Conflicting replay must fail.');
        } catch (McpCashDraftException $exception) {
            self::assertSame('idempotency_conflict', $exception->reason);
        }
        self::assertSame(0, $this->countFacts($companyId));
        self::assertSame('1250.00', $this->connection->fetchOne("SELECT items->0->>'amount' FROM cash_payment_intake_draft WHERE id = ?", [$draft->draftId]));
    }

    public function testClosedPeriodPreventsNewDraftAndCancelledReplayIsInert(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $cash = self::getContainer()->get(CashFacade::class);
        $intake = self::getContainer()->get(PaymentIntakeAction::class);
        $input = $this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId);
        $draft = $cash->createMcpCashDraft($input);
        $intake->cancelMcp($companyId, $actorId, $draft->draftId, 1);
        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-11-01'));
        $this->em->flush();

        self::assertSame('cancelled', $cash->createMcpCashDraft($input)->status);
        self::assertSame(0, $this->countFacts($companyId));
        try {
            $cash->createMcpCashDraft($this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId));
            self::fail('Closed period must reject a new draft.');
        } catch (McpCashDraftException $exception) {
            self::assertSame('period_closed', $exception->reason);
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_payment_intake_draft WHERE company_id = ?', [$companyId]));
    }

    public function testExternalIdentityIsScopedAndEnforcedByTheDatabase(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        [$other, $otherActor, $otherAccount] = $this->fixture(2);
        $companyId = (string) $company->getId();
        $otherId = (string) $other->getId();
        $connectionId = Uuid::uuid7()->toString();
        $cash = self::getContainer()->get(CashFacade::class);
        $first = $cash->createMcpCashDraft($this->input($companyId, $actorId, $connectionId, $accountId));
        $second = $cash->createMcpCashDraft($this->input($otherId, $otherActor, $connectionId, $otherAccount));
        self::assertNotSame($first->draftId, $second->draftId);
        self::assertSame(0, $this->countFacts($otherId));
        $intake = self::getContainer()->get(PaymentIntakeAction::class);
        try {
            $intake->getMcpDraft($otherId, $otherActor, $first->draftId);
            self::fail('The draft belongs to another company.');
        } catch (\DomainException $exception) {
            self::assertSame('Черновик не найден.', $exception->getMessage());
        }

        $third = $cash->createMcpCashDraft($this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId));
        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->transactional(fn () => $this->connection->executeStatement('UPDATE cash_payment_intake_draft SET mcp_connection_id = ? WHERE id = ?', [$connectionId, $third->draftId]));
    }

    public function testForeignCompanyCannotConfirmAnExistingDraft(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        [$other] = $this->fixture(2);
        $other->setUser($company->getUser());
        $this->em->flush();
        $companyId = (string) $company->getId();
        $draft = self::getContainer()->get(CashFacade::class)->createMcpCashDraft(
            $this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId),
        );

        try {
            self::getContainer()->get(PaymentIntakeAction::class)->confirmMcp((string) $other->getId(), $actorId, $draft->draftId, 1, true);
            self::fail('Another company cannot post this draft.');
        } catch (\DomainException $exception) {
            self::assertSame('Черновик не найден.', $exception->getMessage());
        }
        self::assertSame(0, $this->countFacts($companyId));
    }

    public function testForeignAccountIsUnavailable(): void
    {
        [$company, $actorId] = $this->fixture();
        [, , $otherAccount] = $this->fixture(2);
        $companyId = (string) $company->getId();
        try {
            self::getContainer()->get(CashFacade::class)->createMcpCashDraft($this->input($companyId, $actorId, Uuid::uuid7()->toString(), $otherAccount));
            self::fail('Company must not submit a draft for an account it cannot access.');
        } catch (McpCashDraftException $exception) {
            self::assertSame('reference_unavailable', $exception->reason);
        }
        self::assertSame(0, $this->countFacts($companyId));
    }

    public function testLeafCategoryInheritsPaymentDirection(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $parent = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $parent->setName('Приход')->setOperationType(PaymentPlanType::INFLOW);
        $leaf = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $leaf->setName('Продажи')->setParent($parent);
        $this->em->persist($parent);
        $this->em->persist($leaf);
        $this->em->flush();
        $cash = self::getContainer()->get(CashFacade::class);
        $connectionId = Uuid::uuid7()->toString();
        $date = new \DateTimeImmutable('2026-10-10');
        $categoryId = (string) $leaf->getId();
        $cash->createMcpCashDraft(new CreateMcpCashDraft(
            $companyId, $actorId, $connectionId, 'accepted', $accountId, $date, CashDirection::INFLOW, '100.00', categoryId: $categoryId,
        ));
        $this->expectException(McpCashDraftException::class);
        $cash->createMcpCashDraft(new CreateMcpCashDraft(
            $companyId, $actorId, $connectionId, 'rejected', $accountId, $date, CashDirection::OUTFLOW, '100.00', categoryId: $categoryId,
        ));
    }

    public function testConfirmationUsesCurrentCategoryDirectionWithAnAlreadyLoadedParent(): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $parent = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $parent->setName('Приход')->setOperationType(PaymentPlanType::INFLOW);
        $leaf = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $leaf->setName('Продажи')->setParent($parent);
        $this->em->persist($parent);
        $this->em->persist($leaf);
        $this->em->flush();
        $cash = self::getContainer()->get(CashFacade::class);
        $draft = $cash->createMcpCashDraft(new CreateMcpCashDraft(
            $companyId, $actorId, Uuid::uuid7()->toString(), 'later-rejected', $accountId,
            new \DateTimeImmutable('2026-10-10'), CashDirection::INFLOW, '100.00', categoryId: (string) $leaf->getId(),
        ));
        $this->connection->executeStatement('UPDATE cashflow_categories SET operation_type = ? WHERE company_id = ? AND id = ?', [PaymentPlanType::OUTFLOW->value, $companyId, $parent->getId()]);

        try {
            self::getContainer()->get(PaymentIntakeAction::class)->confirmMcp($companyId, $actorId, $draft->draftId, 1, true);
            self::fail('Posting must use the current category direction.');
        } catch (\DomainException $exception) {
            self::assertSame('Статья недоступна или не подходит направлению платежа.', $exception->getMessage());
        }
        self::assertSame(0, $this->countFacts($companyId));
    }

    #[DataProvider('confirmationRevocations')]
    public function testConfirmationRechecksChangedConditions(string $condition, string $message): void
    {
        [$company, $actorId, $accountId] = $this->fixture();
        $companyId = (string) $company->getId();
        $draft = self::getContainer()->get(CashFacade::class)->createMcpCashDraft(
            $this->input($companyId, $actorId, Uuid::uuid7()->toString(), $accountId),
        );
        $balance = $this->connection->fetchOne('SELECT current_balance FROM money_account WHERE id = ?', [$accountId]);
        if ('period' === $condition) {
            $company->setFinanceLockBefore(new \DateTimeImmutable('2026-11-01'));
        } elseif ('ownership' === $condition) {
            $newOwner = UserBuilder::aUser()->withIndex(2)->build();
            $this->em->persist($newOwner);
            $company->setUser($newOwner);
        } else {
            $this->connection->executeStatement('UPDATE money_account SET is_active = false WHERE id = ?', [$accountId]);
        }
        $this->em->flush();

        try {
            self::getContainer()->get(PaymentIntakeAction::class)->confirmMcp($companyId, $actorId, $draft->draftId, 1, true);
            self::fail('The condition changed after creation.');
        } catch (\DomainException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame(0, $this->countFacts($companyId));
        self::assertSame($balance, $this->connection->fetchOne('SELECT current_balance FROM money_account WHERE id = ?', [$accountId]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function confirmationRevocations(): iterable
    {
        yield 'period closed' => ['period', 'Период платежа закрыт.'];
        yield 'ownership revoked' => ['ownership', 'Нет права записи платежей компании.'];
        yield 'account archived' => ['account', 'Выбранный счёт недоступен.'];
    }

    private function countFacts(string $companyId): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM cash_transaction WHERE company_id = ?', [$companyId]);
    }

    /** @return array{Company, string, string} */
    private function fixture(int $index = 1): array
    {
        $actor = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($actor)->build();
        $account = new MoneyAccount(Uuid::uuid7()->toString(), $company, MoneyAccountType::BANK, 'Основной', 'RUB');
        $account->setOpeningBalance('5000.00');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $companyId = (string) $company->getId();
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter($companyId, FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        $pair = new FinancialResponsibilityCenterProject($companyId, $project, $center);
        foreach ([$actor, $company, $account, $project, $center, $pair] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return [$company, (string) $actor->getId(), (string) $account->getId()];
    }

    private function input(string $companyId, string $actorId, string $connectionId, string $accountId, string $amount = '1250.00', ?string $currency = null): CreateMcpCashDraft
    {
        return new CreateMcpCashDraft($companyId, $actorId, $connectionId, 'payment-42', $accountId, new \DateTimeImmutable('2026-10-10'), CashDirection::OUTFLOW, $amount, $currency);
    }
}
