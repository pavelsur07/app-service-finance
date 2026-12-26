<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash;

use App\Cash\Application\Transaction\LinkCashRefundAction;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\CashRefundQuery;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class CashRefundTest extends IntegrationTestCase
{
    public function testPartialRefundsAndCorrection(): void
    {
        $owner = UserBuilder::aUser()->withIndex(9781)->build();
        $company = CompanyBuilder::aCompany()->withIndex(9781)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withIndex(9781)->forCompany($company)->build();
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account);
        $payment = $builder->withAmount('1990.00')->build()->setCounterparty($party);
        $incoming = $builder->withDirection(CashDirection::INFLOW);
        $first = $incoming->withId(Uuid::uuid7()->toString())->withAmount('500.00')->build()->setCounterparty($party);
        $second = $incoming->withId(Uuid::uuid7()->toString())->withAmount('1490.00')->build()->setCounterparty($party);
        $extra = $incoming->withId(Uuid::uuid7()->toString())->withAmount('0.01')->build()->setCounterparty($party);
        foreach ([$owner, $company, $account, $party, $payment, $first, $second, $extra] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $query = new CashRefundQuery($this->connection);
        $link = self::getContainer()->get(LinkCashRefundAction::class);
        $id = (string) $company->getId();
        $p = (string) $payment->getId();
        $a = (string) $first->getId();
        $b = (string) $second->getId();
        $x = (string) $extra->getId();
        $version = $query->candidates($id, $a)[0]['version'];
        self::assertFalse($link(Uuid::uuid7()->toString(), $p, $a, true, $version));
        $company->setFinanceLockBefore(new \DateTimeImmutable('2024-01-16'));
        $this->em->flush();
        self::assertFalse($link($id, $p, $a, true, $version));
        self::assertSame([], $query->candidates($id, $a));
        $company->setFinanceLockBefore(null);
        $this->em->flush();
        self::assertSame([], $query->candidates(Uuid::uuid7()->toString(), $a));
        $hosting = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Хостинг');
        $domain = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Домен');
        $this->em->persist($hosting);
        $this->em->persist($domain);
        $payment->replaceSplits([
            new CashTransactionSplit($payment, $hosting, '990.00', CashTransactionSplitSource::MANUAL),
            new CashTransactionSplit($payment, $domain, '1000.00', CashTransactionSplitSource::MANUAL),
        ]);
        $this->em->flush();
        self::assertFalse($link($id, $p, $a, true, $version));
        $candidate = $query->candidates($id, $a)[0];
        self::assertSame('Домен, Хостинг', $candidate['category']);
        $version = $candidate['version'];
        $stale = $query->candidates($id, $b)[0]['version'];
        self::assertSame($p, $query->candidates($id, $a)[0]['id']);
        self::assertSame([], $query->candidates($id, $b, $a));
        self::assertFalse($link($id, $a, $b, true, $stale));
        self::assertTrue($link($id, $p, $a, true, $version));
        self::assertTrue($link($id, $p, $a, true, $version));
        self::assertSame('1490.00', $query->candidates($id, $b)[0]['available']);
        self::assertSame([], $query->candidates($id, $p));
        self::assertFalse($link($id, $p, $b, true, $stale));
        self::assertTrue($link($id, $p, $b, true, $query->candidates($id, $b)[0]['version']));
        self::assertSame([], $query->candidates($id, $x));
        self::assertFalse($link($id, $p, $x, true, $stale));
        self::assertSame('0.00', $query->links($id, $p)[0]['remaining']);
        self::assertCount(2, $query->links($id, $p));
        self::assertTrue($link($id, $p, $b, false, ''));
        self::assertSame([], $query->links($id, $b));
        self::assertSame('1490.00', $query->links($id, $p)[0]['remaining']);
        $first->setAmount('499.00');
        $this->em->flush();
        self::assertSame([], $query->links($id, $p));
    }
}
