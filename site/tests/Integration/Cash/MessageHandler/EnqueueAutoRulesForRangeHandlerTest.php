<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\MessageHandler;

use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleService;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Cash\MessageHandler\EnqueueAutoRulesForRangeHandler;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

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

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            },
        );

        $handler = new EnqueueAutoRulesForRangeHandler(
            $bus,
            self::getContainer()->get(CashTransactionRepository::class),
            $this->em,
            new NullLogger(),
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
}
