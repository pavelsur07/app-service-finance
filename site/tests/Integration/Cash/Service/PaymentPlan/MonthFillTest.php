<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\PaymentPlan\ChangeTimelineAction;
use App\Cash\Application\PaymentPlan\MonthFillAction;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\FxRateStore;
use App\Company\Entity\Company;
use App\Tests\Integration\Cash\Application\CashTransferFixtures;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Ramsey\Uuid\Uuid;

final class MonthFillTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    /** @return array{Company, CashflowCategory, \App\Cash\Entity\Accounts\MoneyAccount} */
    private function seed(bool $paid = false): array
    {
        [$company, $account] = $this->fixture('USD', 'RUB', false);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Аренда');
        $this->em->persist($category);
        for ($i = 0; $i < ($paid ? 7 : 6); ++$i) {
            $day = (new \DateTimeImmutable('2026-07-05'))->modify("+$i months");
            $tx = new CashTransaction(Uuid::uuid7()->toString(), $company, $account, CashDirection::OUTFLOW, '100.00', 'USD', $day);
            $tx->replaceSplits([new CashTransactionSplit($tx, $category, '100.00', CashTransactionSplitSource::MANUAL)]);
            $this->em->persist($tx);
        }
        $this->em->flush();
        self::getContainer()->get(FxRateStore::class)->upsert('USD', ['2027-01-01' => '90']);

        return [$company, $category, $account];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function fill(Company $company, array $input = []): array
    {
        return self::getContainer()->get(MonthFillAction::class)($company, (string) $company->getUser()?->getId(), $input + ['month' => '2027-01', 'mode' => 'suggest'], new \DateTimeImmutable('2027-01-01'));
    }

    public function testProposalPreviewApplyRetryAndUndo(): void
    {
        [$company] = $this->seed();
        $items = $this->fill($company)['items'];
        self::assertCount(1, $items);
        self::assertTrue($items[0]['selected']);
        self::assertSame('USD', $items[0]['currency']);
        $input = ['rows' => [['key' => $items[0]['key'], 'amount' => '110.00', 'date' => '2027-01-15', 'account' => $items[0]['account'], 'until' => '2027-03-15']]];
        $effect = $this->fill($company, ['mode' => 'preview'] + $input);
        self::assertSame('-110.00', $effect['after']['currencyClosing']['USD']);
        self::assertSame('-110.00', $effect['after']['accountClosing'][$items[0]['account']]['amount']);
        self::assertSame('-9900.00', $effect['after']['closing']);
        self::assertSame('-110.00', $effect['after']['currencyGaps']['USD']['worst']['amount']);
        $db = $this->em->getConnection();
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM payment_plan'));
        $save = ['mode' => 'apply', 'request' => Uuid::uuid7()->toString(), 'review' => $effect['review']] + $input;
        $result = $this->fill($company, $save);
        self::assertSame(3, $result['created']);
        self::assertSame($result, $this->fill($company, $save));
        self::assertNotNull($this->fill($company, ['month' => '2027-02'])['items'][0]['blocked']);
        self::assertSame(3, $db->fetchOne("SELECT COUNT(*) FROM payment_plan WHERE source='AUTOFILL' AND status='PLANNED'"));
        self::assertNotNull($this->fill($company)['items'][0]['blocked']);
        self::getContainer()->get(ChangeTimelineAction::class)($company, (string) $company->getUser()?->getId(), ['action' => 'undo', 'token' => $result['undo']], new \DateTimeImmutable('2027-01-01'));
        self::assertSame(3, $db->fetchOne("SELECT COUNT(*) FROM payment_plan WHERE status='CANCELED'"));
        self::assertNotNull($this->fill($company)['items'][0]['blocked']);
        $this->expectException(\DomainException::class);
        $this->fill($company, $save);
    }

    public function testActualAndMovedPlanBlockCreation(): void
    {
        [$company] = $this->seed(true);
        self::assertNotNull($this->fill($company)['items'][0]['blocked']);
        [$other,$category,$account] = $this->seed();
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $other, $category, new \DateTimeImmutable('2027-01-05'), '100.00');
        $plan->setMoneyAccount($account)->setPlannedAt(new \DateTimeImmutable('2027-02-15'));
        $this->em->persist($plan);
        $this->em->flush();
        self::assertNotNull($this->fill($other)['items'][0]['blocked']);
    }

    public function testChangedSelectionRequiresFreshReview(): void
    {
        [$company] = $this->seed();
        $item = $this->fill($company)['items'][0];
        $input = ['rows' => [$item]];
        $before = $this->fill($company, ['mode' => 'preview'] + $input);
        $input['rows'][0]['amount'] = '200.00';
        $this->expectException(\DomainException::class);
        $this->fill($company, ['mode' => 'apply', 'request' => Uuid::uuid7()->toString(), 'review' => $before['review']] + $input);
    }

    public function testAprilGap(): void
    {
        [$company] = $this->seed();
        $month = ['month' => '2027-04'];
        $item = $this->fill($company, $month)['items'][0];
        $result = $this->fill($company, $month + ['mode' => 'preview', 'rows' => [$item]]);
        self::assertSame('2027-04-05', $result['after']['gap']['start']);
    }

    public function testOtherCompanyAccount(): void
    {
        [$company] = $this->seed();
        [,,$other] = $this->seed();
        $item = $this->fill($company)['items'][0];
        $item['account'] = $other->getId();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->fill($company, ['mode' => 'preview', 'rows' => [$item]]);
    }

    public function testChangedBatchCannotBePartiallyUndone(): void
    {
        [$company] = $this->seed();
        $item = $this->fill($company)['items'][0];
        $rows = ['rows' => [$item + ['until' => '2027-03-15']]];
        $effect = $this->fill($company, ['mode' => 'preview'] + $rows);
        $result = $this->fill($company, ['mode' => 'apply', 'request' => Uuid::uuid7()->toString(), 'review' => $effect['review']] + $rows);
        $db = $this->em->getConnection();
        $db->executeStatement("UPDATE payment_plan SET version=version+1 WHERE expected_at='2027-03-05'");
        try {
            self::getContainer()->get(ChangeTimelineAction::class)($company, (string) $company->getUser()?->getId(), ['action' => 'undo', 'token' => $result['undo']], new \DateTimeImmutable('2027-01-01'));
            self::fail('Изменённый пакет нельзя отменять');
        } catch (\DomainException $e) {
            self::assertStringContainsString('изменён', $e->getMessage());
        }
        self::assertSame(3, $db->fetchOne("SELECT COUNT(*) FROM payment_plan WHERE status='PLANNED'"));
    }

    public function testIndependentProposals(): void
    {
        [$company,$category,$account] = $this->seed();
        $db = $this->em->getConnection();
        $db->executeStatement("UPDATE cash_transaction SET description='Телефон'");
        foreach (['06' => 'Интернет', '07' => 'Подписка', '08' => 'Подписка'] as $day => $purpose) {
            $tx = new CashTransaction(Uuid::uuid7()->toString(), $company, $account, CashDirection::OUTFLOW, '100.00', 'USD', new \DateTimeImmutable('2026-12-'.$day));
            $tx->setDescription($purpose);
            $tx->replaceSplits([new CashTransactionSplit($tx, $category, '100.00', CashTransactionSplitSource::MANUAL)]);
            $this->em->persist($tx);
        }
        $this->em->flush();
        $rows = ['rows' => $this->fill($company)['items']];
        self::assertCount(4, $rows['rows']);
        $preview = $this->fill($company, ['mode' => 'preview'] + $rows);
        $result = $this->fill($company, ['mode' => 'apply', 'review' => $preview['review'], 'request' => Uuid::uuid7()->toString()] + $rows);
        self::assertSame(4, $result['created']);
        self::assertSame(3, $db->fetchOne('SELECT COUNT(DISTINCT comment) FROM payment_plan'));
    }

    public function testMovedOccurrenceAfterRepeatEndIsDetectedDuringPreview(): void
    {
        [$company] = $this->seed();
        $month = ['month' => '2027-03'];
        $march = $this->fill($company, $month)['items'][0];
        $march['date'] = '2027-03-20';
        $input = $month + ['rows' => [$march]];
        $effect = $this->fill($company, ['mode' => 'preview'] + $input);
        $this->fill($company, ['mode' => 'apply', 'request' => Uuid::uuid7()->toString(), 'review' => $effect['review']] + $input);
        $jan = $this->fill($company)['items'][0];
        $this->expectException(\DomainException::class);
        $this->fill($company, ['mode' => 'preview', 'rows' => [$jan + ['until' => '2027-03-05']]]);
    }
}
