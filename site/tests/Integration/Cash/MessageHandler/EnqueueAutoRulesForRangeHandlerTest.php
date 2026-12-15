<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\MessageHandler;

use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleService;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Infrastructure\Doctrine\CashAutoRuleCommitBarrier;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Cash\MessageHandler\EnqueueAutoRulesForRangeHandler;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class EnqueueAutoRulesForRangeHandlerTest extends IntegrationTestCase
{
    public function testEnqueuesOnlyActiveTransactionsFromOpenPeriod(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $company->setFinanceLockBefore(new \DateTimeImmutable('2024-01-15'));
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();

        $locked = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $locked->setOccurredAt(new \DateTimeImmutable('2024-01-14'));

        $boundary = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $boundary->setOccurredAt(new \DateTimeImmutable('2024-01-15'));

        $open = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $open->setOccurredAt(new \DateTimeImmutable('2024-01-16'));

        $deleted = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $deleted->setOccurredAt(new \DateTimeImmutable('2024-01-16'));
        $deleted->markDeleted(null);

        $other = MoneyAccountBuilder::aMoneyAccount()->withIndex(2)->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->asTransfer();
        $source = $builder->build();
        $target = $builder->withId(Uuid::uuid7()->toString())->withMoneyAccount($other)->withDirection(CashDirection::INFLOW)->build();
        $transfer = new CashTransfer(Uuid::uuid7()->toString(), $company, $source, $target, 'transfer');
        $boundary->setIsTransfer(true); // Самостоятельная операция с флагом.
        $open->setDescription('Комиссия за перевод');
        foreach ([$other, $source, $target, $transfer] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->persist($locked);
        $this->em->persist($boundary);
        $this->em->persist($open);
        $this->em->persist($deleted);
        $this->em->flush();

        $rules = self::getContainer()->get(CashTransactionAutoRuleService::class);
        self::assertNull($rules->getSkipReason($boundary));
        foreach ([$source, $target] as $leg) {
            self::assertSame('SKIPPED_TRANSFER_LEG', $rules->getSkipReason($leg)?->value);
            self::assertSame('SKIPPED_TRANSFER_LEG', $rules->previewTransaction($leg)['skipReason']?->value);
        }

        $this->em->clear();
        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(
            function (object $message) use (&$dispatched): Envelope {
                self::assertArrayNotHasKey(CashTransaction::class, $this->em->getUnitOfWork()->getIdentityMap());
                $dispatched[] = $message;

                return new Envelope($message);
            },
        );

        $handler = new EnqueueAutoRulesForRangeHandler(
            $bus,
            self::getContainer()->get(CashTransactionRepository::class),
            $this->em,
            new NullLogger(),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
        );

        $handler(new EnqueueAutoRulesForRange(
            (string) $company->getId(),
            new \DateTimeImmutable('2024-01-01'),
            new \DateTimeImmutable('2024-01-31'),
            mode: CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED,
            initiatedByUserId: (string) $user->getId(),
        ));

        self::assertCount(2, $dispatched);
        self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $dispatched[0]);
        self::assertSame($boundary->getId(), $dispatched[0]->transactionId);
        self::assertSame($open->getId(), $dispatched[1]->transactionId);
        $correlationId = $dispatched[0]->correlationId;
        self::assertIsString($correlationId);
        self::assertTrue(Uuid::isValid($correlationId));
        self::assertSame([$correlationId, $correlationId], array_column($dispatched, 'correlationId'));
        self::assertSame(
            [CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED, CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED],
            array_column($dispatched, 'mode'),
        );
        self::assertSame([(string) $user->getId(), (string) $user->getId()], array_column($dispatched, 'initiatedByUserId'));
    }

    public function testRetryAfterPartialDispatchKeepsScopeAndMessageMetadata(): void
    {
        $owner = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($owner)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $otherAccount = MoneyAccountBuilder::aMoneyAccount()->withIndex(2)->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $foreignAccount = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($otherCompany)->build();
        $first = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build();
        $first->setOccurredAt(new \DateTimeImmutable('2024-01-15'));
        $second = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build();
        $second->setOccurredAt(new \DateTimeImmutable('2024-01-16'));
        $outside = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build();
        $outside->setOccurredAt(new \DateTimeImmutable('2024-01-17'));
        $other = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($otherAccount)->build();
        $foreign = CashTransactionBuilder::aCashTransaction()->forCompany($otherCompany)->withMoneyAccount($foreignAccount)->build();
        foreach ([$owner, $company, $otherCompany, $account, $otherAccount, $foreignAccount, $first, $second, $outside, $other, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->em->clear();

        $transport = new InMemoryTransport();
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use ($transport, $second): Envelope {
            self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $message);
            if ($second->getId() === $message->transactionId && 1 === count($transport->getSent())) {
                throw new \RuntimeException('Transport unavailable');
            }

            return $transport->send(new Envelope($message));
        });
        $deferred = new InMemoryTransport();
        $deferredBus = $this->createStub(MessageBusInterface::class);
        $deferredBus->method('dispatch')->willReturnCallback(
            static fn (object $message, array $stamps): Envelope => $deferred->send(Envelope::wrap($message, $stamps)),
        );
        $handler = new EnqueueAutoRulesForRangeHandler(
            $bus,
            self::getContainer()->get(CashTransactionRepository::class),
            $this->em,
            new NullLogger(),
            new CashAutoRuleCommitBarrier($deferredBus),
        );
        $producer = DriverManager::getConnection($this->connection->getParams());
        $producer->beginTransaction();
        $correlationId = Uuid::uuid7()->toString();
        $message = new EnqueueAutoRulesForRange(
            (string) $company->getId(),
            from: new \DateTimeImmutable('2024-01-15'),
            to: new \DateTimeImmutable('2024-01-16'),
            moneyAccountIds: [(string) $account->getId(), (string) $foreignAccount->getId()],
            correlationId: $correlationId,
            mode: CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED,
            initiatedByUserId: (string) $owner->getId(),
            producerTransactionId: (string) $producer->fetchOne('SELECT pg_current_xact_id()::text'),
        );

        $last = new Envelope($message);
        try {
            for ($i = 0; $i < 4; ++$i) {
                $handler($message);
                $last = array_slice($deferred->getSent(), -1)[0];
                self::assertSame(10000, $last->last(DelayStamp::class)?->getDelay());
                self::assertNull($last->last(RedeliveryStamp::class));
                $message = $last->getMessage();
                self::assertInstanceOf(EnqueueAutoRulesForRange::class, $message);
            }
            self::assertSame([], $transport->get());
            $producer->commit();
        } finally {
            $producer->close();
        }

        try {
            $handler($message);
            self::fail('A failed child dispatch must fail the range delivery.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Transport unavailable', $exception->getMessage());
            $failed = new WorkerMessageFailedEvent($last, 'async_pipeline', $exception);
            $retry = new SendFailedMessageForRetryListener(
                new ServiceLocator(['async_pipeline' => static fn (): InMemoryTransport => $deferred]),
                new ServiceLocator(['async_pipeline' => static fn (): MultiplierRetryStrategy => new MultiplierRetryStrategy(maxRetries: 3)]),
            );
            $retry->onMessageFailed($failed);
            self::assertTrue($failed->willRetry());
        }

        $retried = array_slice($deferred->getSent(), -1)[0];
        self::assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($retried));
        $message = $retried->getMessage();
        self::assertInstanceOf(EnqueueAutoRulesForRange::class, $message);
        $handler($message);
        $dispatched = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent());
        self::assertSame([$first->getId(), $first->getId(), $second->getId()], array_column($dispatched, 'transactionId'));
        self::assertSame(array_fill(0, 3, $company->getId()), array_column($dispatched, 'companyId'));
        self::assertSame(array_fill(0, 3, $correlationId), array_column($dispatched, 'correlationId'));
        self::assertSame(array_fill(0, 3, CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED), array_column($dispatched, 'mode'));
        self::assertSame(array_fill(0, 3, $owner->getId()), array_column($dispatched, 'initiatedByUserId'));
    }

    public function testExpiredProducerStatusDispatchesOnlyTheOriginatingOperation(): void
    {
        $transport = new InMemoryTransport();
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => $transport->send(Envelope::wrap($message)));
        $handler = new EnqueueAutoRulesForRangeHandler(
            $bus,
            self::getContainer()->get(CashTransactionRepository::class),
            $this->em,
            new NullLogger(),
            new CashAutoRuleCommitBarrier($bus),
        );
        $companyId = Uuid::uuid7()->toString();
        $actorId = Uuid::uuid7()->toString();
        $operationId = Uuid::uuid7()->toString();
        $correlationId = Uuid::uuid7()->toString();
        $handler(new EnqueueAutoRulesForRange(
            $companyId,
            correlationId: $correlationId,
            mode: CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED,
            initiatedByUserId: $actorId,
            producerTransactionId: '3',
            producerCashTransactionId: $operationId,
        ));
        $sent = $transport->getSent();
        self::assertCount(1, $sent);
        $child = $sent[0]->getMessage();
        self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $child);
        self::assertSame($operationId, $child->transactionId);
        self::assertSame($companyId, $child->companyId);
        self::assertSame($correlationId, $child->correlationId);
        self::assertSame(CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED, $child->mode);
        self::assertSame($actorId, $child->initiatedByUserId);
    }
}
