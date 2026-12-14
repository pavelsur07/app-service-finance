<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Command;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Снятие банка-контрагента с оплат картой, загруженных до того, как импорт перестал его ставить.
 */
final class ClearCardPurchaseBankCounterpartyCommandTest extends IntegrationTestCase
{
    private const CARD_PURPOSE = 'Расчеты через ТУ 3311797433117974\RU\Innopolis\TIMEWEB CLOUD по чеку 22.11.26,28N84S по карте 220015++++++5947. MCC7372';
    private const FEE_PURPOSE = 'Комиссия за обслуживание карты 220015++++++5947 за ноябрь';

    public function testDryRunReportsWithoutChangingData(): void
    {
        $company = $this->company();
        $purchase = $this->transaction($company, self::CARD_PURPOSE, $this->counterparty($company, 'АО "Альфа-Банк"'));
        $this->em->flush();
        $this->transport()->reset();

        $tester = $this->runCommand([(string) $company->getId()]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $this->display($tester);
        self::assertStringContainsString('Read-only режим', $display);
        self::assertStringContainsString('АО "Альфа-Банк": 1 на 1000.00', $display);
        $this->em->clear();
        self::assertNotNull($this->reload($purchase)->getCounterparty(), 'Без --execute данные не меняются.');
        self::assertSame([], $this->queuedCompanyIds());
    }

    public function testExecuteClearsBankOnlyOnCardPurchasesOfOwnCompany(): void
    {
        $company = $this->company();
        $bank = $this->counterparty($company, 'АО "Альфа-Банк"');
        $purchase = $this->transaction($company, self::CARD_PURPOSE, $bank);
        $fee = $this->transaction($company, self::FEE_PURPOSE, $bank);
        $withMerchant = $this->transaction($company, self::CARD_PURPOSE, $this->counterparty($company, 'ООО "ТАЙМВЭБ.КЛАУД"'));
        $deleted = $this->transaction($company, self::CARD_PURPOSE, $bank);
        $deleted->markDeleted('user-1', 'дубль');
        $other = $this->company();
        $foreign = $this->transaction($other, self::CARD_PURPOSE, $this->counterparty($other, 'АО "Альфа-Банк"'));
        $this->em->flush();
        $this->transport()->reset();

        $tester = $this->runCommand([(string) $company->getId()], ['--execute' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Банк снят: 1', $this->display($tester));
        $this->em->clear();
        self::assertNull($this->reload($purchase)->getCounterparty()?->getName());
        self::assertSame('АО "Альфа-Банк"', $this->reload($fee)->getCounterparty()?->getName(), 'Комиссия банка остаётся на банке.');
        self::assertSame('ООО "ТАЙМВЭБ.КЛАУД"', $this->reload($withMerchant)->getCounterparty()?->getName(), 'Продавец не трогается.');
        self::assertNotNull($this->reload($deleted)->getCounterparty(), 'Удалённые операции не трогаются.');
        self::assertNotNull($this->reload($foreign)->getCounterparty(), 'Операции другой компании не трогаются.');
        self::assertSame([(string) $company->getId()], $this->queuedCompanyIds(), 'Автоправила ставятся в очередь только для изменённой компании.');
        $journal = $this->em->getConnection()->fetchFirstColumn(
            "SELECT diff FROM audit_log WHERE company_id = :company AND entity_id = :id AND action = 'UPDATE'",
            ['company' => (string) $company->getId(), 'id' => $purchase->getId()],
        );
        self::assertCount(1, $journal, 'Снятие банка видно в журнале изменений операции.');
        self::assertSame(
            ['before' => $bank->getId(), 'after' => null],
            json_decode((string) $journal[0], true, flags: \JSON_THROW_ON_ERROR)['changes']['counterparty'] ?? null,
        );
    }

    public function testSecondRunIsNoOp(): void
    {
        $company = $this->company();
        $this->transaction($company, self::CARD_PURPOSE, $this->counterparty($company, 'АО "Альфа-Банк"'));
        $this->em->flush();
        $this->runCommand([(string) $company->getId()], ['--execute' => true]);
        $this->transport()->reset();

        $tester = $this->runCommand([(string) $company->getId()], ['--execute' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Снимать нечего', $this->display($tester));
        self::assertSame([], $this->queuedCompanyIds(), 'Повторный запуск правила в очередь не ставит.');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            "SELECT count(*) FROM audit_log WHERE company_id = :company AND action = 'UPDATE'",
            ['company' => (string) $company->getId()],
        ), 'Повторный запуск журнал не пополняет.');
    }

    public function testSeveralCompaniesAreProcessedInOneRun(): void
    {
        $first = $this->company();
        $second = $this->company();
        $firstPurchase = $this->transaction($first, self::CARD_PURPOSE, $this->counterparty($first, 'АО "Альфа-Банк"'));
        $secondPurchase = $this->transaction($second, self::CARD_PURPOSE, $this->counterparty($second, 'ООО "Банк Точка"'));
        $this->em->flush();

        $tester = $this->runCommand([(string) $first->getId(), (string) $second->getId()], ['--execute' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->em->clear();
        self::assertNull($this->reload($firstPurchase)->getCounterparty()?->getName());
        self::assertNull($this->reload($secondPurchase)->getCounterparty()?->getName());
    }

    public function testLockedPeriodRejectsCompanyWithoutChanges(): void
    {
        $company = $this->company();
        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-12-01'));
        $purchase = $this->transaction($company, self::CARD_PURPOSE, $this->counterparty($company, 'АО "Альфа-Банк"'));
        $this->em->flush();
        $this->transport()->reset();

        $dryRun = $this->runCommand([(string) $company->getId()]);
        $tester = $this->runCommand([(string) $company->getId()], ['--execute' => true]);

        self::assertStringContainsString('закрытом периоде', $this->display($dryRun));
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('закрытом периоде', $this->display($tester));
        $this->em->clear();
        self::assertNotNull($this->reload($purchase)->getCounterparty());
        self::assertSame([], $this->queuedCompanyIds());
    }

    public function testUnknownCompanyFailsAndOthersAreStillProcessed(): void
    {
        $company = $this->company();
        $purchase = $this->transaction($company, self::CARD_PURPOSE, $this->counterparty($company, 'АО "Альфа-Банк"'));
        $this->em->flush();

        $tester = $this->runCommand(['not-a-uuid', Uuid::uuid4()->toString(), (string) $company->getId()], ['--execute' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(2, substr_count($this->display($tester), 'не найдена'));
        $this->em->clear();
        self::assertNull($this->reload($purchase)->getCounterparty()?->getName());
    }

    /**
     * @param list<string> $companyIds
     * @param array<string, mixed> $options
     */
    private function runCommand(array $companyIds, array $options = []): CommandTester
    {
        \assert(null !== self::$kernel);
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:cash:card-purchases:clear-bank-counterparty'));
        $tester->execute(['companyIds' => $companyIds] + $options);

        return $tester;
    }

    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/u', ' ', $tester->getDisplay());
    }

    /** Создание контрагентов в фикстурах само ставит автоправила в очередь, поэтому её сбрасывают перед запуском. */
    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /** @return list<string> компании, для которых в очереди стоит применение автоправил */
    private function queuedCompanyIds(): array
    {
        $ids = [];
        foreach ($this->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof EnqueueAutoRulesForRange || $message instanceof ApplyAutoRulesForTransaction) {
                $ids[$message->companyId] = $message->companyId;
            }
        }

        return array_values($ids);
    }

    private function reload(CashTransaction $transaction): CashTransaction
    {
        $found = $this->em->find(CashTransaction::class, $transaction->getId());
        \assert($found instanceof CashTransaction);

        return $found;
    }

    private function company(): Company
    {
        $owner = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail(sprintf('user+%s@example.test', Uuid::uuid4()->toString()))
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($owner)
            ->build();
        $this->em->persist($owner);
        $this->em->persist($company);
        $this->em->flush();

        return $company;
    }

    private function counterparty(Company $company, string $name): Counterparty
    {
        $counterparty = CounterpartyBuilder::aCounterparty()
            ->withId(Uuid::uuid4()->toString())
            ->withCompany($company)
            ->withName($name)
            ->build();
        $this->em->persist($counterparty);

        return $counterparty;
    }

    private function transaction(Company $company, string $description, Counterparty $counterparty): CashTransaction
    {
        $account = $this->em->getRepository(MoneyAccount::class)->findOneBy(['company' => $company]);
        if (null === $account) {
            $account = MoneyAccountBuilder::aMoneyAccount()
                ->withId(Uuid::uuid4()->toString())
                ->forCompany($company)
                ->build();
            $this->em->persist($account);
            $this->em->flush();
        }
        $transaction = new CashTransaction(
            Uuid::uuid4()->toString(),
            $company,
            $account,
            CashDirection::OUTFLOW,
            '1000.00',
            'RUB',
            new \DateTimeImmutable('2026-11-22'),
        );
        $transaction->setDescription($description)->setCounterparty($counterparty);
        $this->em->persist($transaction);

        return $transaction;
    }
}
