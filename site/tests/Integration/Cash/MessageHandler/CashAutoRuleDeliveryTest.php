<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\MessageHandler;

use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\AutoRule\DebouncedRangeEnqueuer;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\EventListener\CashTransactionAutoRulesListener;
use App\Cash\Infrastructure\Doctrine\CashAutoRuleCommitBarrier;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Cash\MessageHandler\EnqueueAutoRulesForRangeHandler;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

final class CashAutoRuleDeliveryTest extends PostgresResetTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRangeAndFallbackSeeLateCommitsAndIgnoreRollback(bool $rollbackSavepoint): void
    {
        $owner = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(
            Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::OUTFLOW, $category,
        );
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'HOSTKEY',
        ));
        foreach ([$owner, $company, $account, $category, $rule] as $entity) {
            $this->em->persist($entity);
        }
        $existing = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build();
        $existing->setOccurredAt($existing->getOccurredAt()->modify('+1 day'));
        $this->em->persist($existing);
        self::getContainer()->get(AutoRuleDispatchGuard::class)->suppress($this->em->flush(...));
        $this->em->clear();

        $notices = new InMemoryTransport(new PhpSerializer());
        $children = new InMemoryTransport();
        $noticesBus = $this->busFor($notices);
        $childrenBus = $this->busFor($children);
        $producer = DriverManager::getConnection($this->connection->getParams());
        $events = new EventManager();
        $events->addEventListener(
            [Events::onFlush, Events::postPersist, Events::postUpdate],
            new CashTransactionAutoRulesListener($noticesBus, new DebouncedRangeEnqueuer(new LockFactory(new InMemoryStore())), new AutoRuleDispatchGuard()),
        );
        $writer = new EntityManager($producer, $this->em->getConfiguration(), $events);
        $range = new EnqueueAutoRulesForRangeHandler(
            $childrenBus,
            self::getContainer()->get(CashTransactionRepository::class),
            $this->em,
            new NullLogger(),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
        );
        $deferred = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(InMemoryTransport::class, $deferred);
        $apply = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        $writerCompany = $writer->getReference(Company::class, $company->getId());
        $writerAccount = $writer->getReference(MoneyAccount::class, $account->getId());
        self::assertInstanceOf(Company::class, $writerCompany);
        self::assertInstanceOf(MoneyAccount::class, $writerAccount);
        $builder = CashTransactionBuilder::aCashTransaction()
            ->forCompany($writerCompany)
            ->withMoneyAccount($writerAccount)
            ->withAmount('1990.00');
        $first = $builder->build()->setDescription('HOSTKEY');

        try {
            $producer->beginTransaction();
            $writer->persist($first);
            $writer->flush();
            $messages = self::messages($notices);
            self::assertCount(1, $messages);
            $rangeNotice = $messages[0];
            self::assertInstanceOf(EnqueueAutoRulesForRange::class, $rangeNotice);
            $range($rangeNotice);
            self::assertDeferred($deferred, $rangeNotice);
            self::assertSame([], self::messages($children));

            $producer->commit();
            $producer->beginTransaction();
            $late = $builder->withId(Uuid::uuid7()->toString())->build()->setDescription('Назначение уточняется');
            $writer->persist($late);
            $writer->flush();
            $messages = self::messages($notices);
            self::assertCount(2, $messages);
            $fallbackNotice = $messages[1];
            self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $fallbackNotice);

            $range($rangeNotice);
            $firstBatch = self::messages($children);
            self::assertSame([$first->getId()], array_column($firstBatch, 'transactionId'));
            self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $firstBatch[0]);
            $apply($firstBatch[0]);
            $apply($fallbackNotice);
            self::assertDeferred($deferred, $fallbackNotice);
            $late->setDescription('Оплата HOSTKEY');
            $writer->flush();
            $producer->commit();

            $apply($fallbackNotice);
            $range($rangeNotice);
            $dispatched = self::messages($children);
            self::assertEqualsCanonicalizing([$first->getId(), $first->getId(), $late->getId()], array_column($dispatched, 'transactionId'));
            foreach (array_slice($dispatched, 1) as $child) {
                self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $child);
                $apply($child);
            }
            self::assertSame($category->getId(), $this->connection->fetchOne(
                'SELECT cashflow_category_id FROM cash_transaction WHERE id = ? AND company_id = ?',
                [$late->getId(), $company->getId()],
            ));
            self::assertSame(1, (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND company_id = ? AND diff::jsonb -> 'autoRules' IS NOT NULL",
                [$late->getId(), $company->getId()],
            ));

            $producer->beginTransaction();
            if ($rollbackSavepoint) {
                $producer->beginTransaction();
            }
            $aborted = $builder->withId(Uuid::uuid7()->toString())->build()->setDescription('HOSTKEY')->setOccurredAt($late->getOccurredAt()->modify('+1 day'));
            $writer->persist($aborted);
            $writer->flush();
            $messages = self::messages($notices);
            self::assertCount(4, $messages);
            $abortedNotice = $messages[3];
            self::assertInstanceOf(EnqueueAutoRulesForRange::class, $abortedNotice);
            $producer->rollBack();
            if ($rollbackSavepoint) {
                $producer->commit();
            }
            $range($abortedNotice);
            self::assertCount(3, self::messages($children));

            $retry = $builder->withId(Uuid::uuid7()->toString())->build()
                ->setDescription('HOSTKEY')->setOccurredAt($aborted->getOccurredAt());
            $writer->persist($retry);
            $writer->flush();
            $messages = self::messages($notices);
            self::assertCount(5, $messages);
            self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $messages[4]);
            $apply($messages[4]);
            self::assertSame([$category->getId(), null], [
                $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$retry->getId()]),
                $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$existing->getId()]),
            ]);
        } finally {
            $producer->close();
        }
    }

    private function busFor(InMemoryTransport $transport): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(
            static fn (object $message, array $stamps = []): Envelope => $transport->send(Envelope::wrap($message, $stamps)),
        );

        return $bus;
    }

    /**
     * @return list<object>
     *
     * @phpstan-impure
     */
    private static function messages(InMemoryTransport $transport): array
    {
        return array_values(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()));
    }

    private static function assertDeferred(InMemoryTransport $transport, object $message): void
    {
        $sent = $transport->getSent();
        $last = end($sent);
        self::assertInstanceOf(Envelope::class, $last);
        self::assertEquals($message, $last->getMessage());
        self::assertSame(10000, $last->last(DelayStamp::class)?->getDelay());
    }
}
