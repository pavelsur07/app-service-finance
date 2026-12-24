<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\Document\DecideRefundPlAction;
use App\Cash\Application\Service\Document\RefundPlReview;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\SoftDeleteDocumentAction;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class RefundPlTest extends IntegrationTestCase
{
    private string $company;
    private string $actor;
    private string $payment;
    private string $refund;
    private RefundPlReview $review;
    private DecideRefundPlAction $action;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = UserBuilder::aUser()->withIndex(9791)->build();
        $company = CompanyBuilder::aCompany()->withIndex(9791)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withIndex(9791)->forCompany($company)->build();
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Проект');
        $pl = (new PLCategory(Uuid::uuid7()->toString(), $company))->setName('Хостинг')->setFlow(PLFlow::EXPENSE);
        $category = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Хостинг')->setPlCategory($pl)->setAllowPlDocument(true);
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($category);
        $payment = $builder->withAmount('1990.00')->build()->setCounterparty($party)->setProjectDirection($project);
        $refund = $builder->withId(Uuid::uuid7()->toString())->withDirection(CashDirection::INFLOW)->withAmount('500.00')->build()->setCounterparty($party);
        foreach ([$owner, $company, $account, $party, $project, $pl, $category, $payment, $refund] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->company = (string) $company->getId();
        $this->actor = (string) $owner->getId();
        $this->payment = (string) $payment->getId();
        $this->refund = (string) $refund->getId();
        $this->connection->insert('cash_refund', ['company_id' => $this->company, 'original_id' => $this->payment, 'refund_id' => $this->refund]);
        $this->review = self::getContainer()->get(RefundPlReview::class);
        $this->action = self::getContainer()->get(DecideRefundPlAction::class);
    }

    private function decide(string $choice, ?string $version = null): void
    {
        $version ??= $this->review->plan($this->company, $this->refund)->version;
        ($this->action)($this->company, $this->refund, $this->actor, $choice, $version);
    }

    private function countDocuments(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id = ?', [$this->company]);
    }

    public function testReverseOnceAndRelinkHistory(): void
    {
        $plan = $this->review->plan($this->company, $this->refund);
        self::assertSame('1990.00', $plan->available);
        self::assertSame('-1490.00', $plan->profitChange('reverse'));
        self::assertSame('0.00', $plan->profitChange('exclude'));
        self::assertSame('-1990.00', $plan->profitChange('keep'));
        $this->decide('reverse', $plan->version);
        $this->decide('reverse', $plan->version);
        self::assertSame(2, $this->countDocuments());
        self::assertSame('1490.00', $this->review->plan($this->company, $this->refund)->available);
        self::assertSame('1490.00', $this->connection->fetchOne('SELECT SUM(amount_expense) FROM pl_daily_totals WHERE company_id = ?', [$this->company]));
        $this->decide('reset');
        $this->decide('reverse');
        self::assertSame(2, $this->countDocuments());
        $original = $this->connection->fetchOne('SELECT original_document_id FROM cash_refund_pl WHERE company_id = ?', [$this->company]);
        $this->expectException(\DomainException::class);
        self::getContainer()->get(SoftDeleteDocumentAction::class)($this->company, $original);
    }

    public function testPreviewUsesTheSameDefaultProjectAsPosting(): void
    {
        $pair = $this->review->plan($this->company, $this->refund);
        $project = $pair->original->getProjectDirection();
        self::assertNotNull($project);
        $project->setName('Общий');
        $pair->original->setProjectDirection(null);
        $pair->refund->setProjectDirection($project);
        $this->em->flush();
        $this->em->clear();
        $plan = $this->review->plan($this->company, $this->refund);
        self::assertFalse($plan->differentAnalytics);
        $plan->refund->setProjectDirection(null);
        $this->em->flush();
        $this->em->clear();
        $plan = $this->review->plan($this->company, $this->refund);
        self::assertFalse($plan->differentAnalytics);
        $this->decide('reverse', $plan->version);
        self::assertFalse($this->review->plan($this->company, $this->refund)->differentAnalytics);
    }

    public function testExcludedAdvanceNeedsSeparateRecognition(): void
    {
        $this->decide('exclude');
        self::assertSame(0, $this->countDocuments());
        $this->decide('balance');
        self::assertSame(1, $this->countDocuments());
        self::assertSame('1490.00', $this->connection->fetchOne('SELECT allocated_amount FROM cash_transaction WHERE company_id = ? AND id = ?', [$this->company, $this->payment]));
    }

    public function testKeepCreatesOnlyOriginal(): void
    {
        $this->decide('keep');
        self::assertSame(1, $this->countDocuments());
        self::assertSame('1990.00', $this->connection->fetchOne('SELECT SUM(amount_expense) FROM pl_daily_totals WHERE company_id = ?', [$this->company]));
    }

    public function testRecognizedAmountLimitsStorno(): void
    {
        $this->decide('keep');
        $this->decide('reset');
        $this->connection->executeStatement('UPDATE document_operations SET amount = 400 WHERE document_id IN (SELECT id FROM documents WHERE company_id = ?)', [$this->company]);
        $this->em->clear();
        $plan = $this->review->plan($this->company, $this->refund);
        self::assertSame('400.00', $plan->available);
        self::assertNotContains('reverse', $plan->choices);
        $this->expectException(\DomainException::class);
        $this->decide('reverse');
    }

    public function testRemovalOfOriginalIsRefusedWhileStornoExistsAfterReset(): void
    {
        $this->decide('reverse');
        $this->decide('reset');
        $source = $this->review->plan($this->company, $this->refund)->source;
        self::assertNotNull($source);
        $this->expectException(\DomainException::class);
        self::getContainer()->get(SoftDeleteDocumentAction::class)($this->company, (string) $source->getId());
    }

    public function testClosedPeriodRejectsEvenAnOldForm(): void
    {
        $version = $this->review->plan($this->company, $this->refund)->version;
        $this->connection->update('companies', ['finance_lock_before' => '2025-01-01'], ['id' => $this->company]);
        $this->expectException(\DomainException::class);
        $this->decide('reverse', $version);
    }

    public function testResetDoesNotAllowDetachingActiveStorno(): void
    {
        $this->decide('reverse');
        $this->decide('reset');
        $link = self::getContainer()->get(\App\Cash\Application\Transaction\LinkCashRefundAction::class);
        self::assertFalse($link($this->company, $this->payment, $this->refund, false, ''));
    }

    public function testConfirmedCategoryCannotChangeFlow(): void
    {
        $this->decide('reverse');
        $category = $this->review->plan($this->company, $this->refund)->category;
        self::assertNotNull($category);
        $category->setFlow(PLFlow::NONE);
        $this->expectException(\App\Finance\Exception\PLCategoryFlowChangeException::class);
        self::getContainer()->get(\App\Finance\Application\SavePLCategoryAction::class)($category, PLFlow::EXPENSE);
    }

    public function testMistakenLinkToOrdinaryIncomeCanBeRemoved(): void
    {
        $this->decide('reverse');
        $this->decide('reset');
        $doc = $this->review->plan($this->company, $this->refund)->reversal;
        self::assertNotNull($doc);
        $income = (new PLCategory(Uuid::uuid7()->toString(), $doc->getCompany()))->setName('Продажи')->setFlow(PLFlow::INCOME);
        $this->em->persist($income);
        $doc->getOperations()->get(0)?->setCategory($income);
        $this->em->flush();
        $link = self::getContainer()->get(\App\Cash\Application\Transaction\LinkCashRefundAction::class);
        self::assertTrue($link($this->company, $this->payment, $this->refund, false, ''));
        self::assertSame(2, $this->countDocuments());
    }

    public function testCannotRestoreStornoAlone(): void
    {
        $this->decide('reverse');
        $this->decide('reset');
        $pair = $this->review->plan($this->company, $this->refund);
        $delete = self::getContainer()->get(SoftDeleteDocumentAction::class);
        $delete($this->company, (string) $pair->reversal?->getId());
        $delete($this->company, (string) $pair->source?->getId());
        $this->expectException(\DomainException::class);
        self::getContainer()->get(\App\Finance\Application\RestoreDocumentAction::class)($this->company, (string) $pair->reversal?->getId());
    }

    public function testMovedSourceInvalidatesConfirmation(): void
    {
        $this->decide('keep');
        $this->decide('reset');
        $version = $this->review->plan($this->company, $this->refund)->version;
        $this->connection->update('documents', ['date' => '2024-01-01'], ['company_id' => $this->company]);
        $this->expectException(\DomainException::class);
        $this->decide('reverse', $version);
    }

    public function testNetBalanceIsNotReversedAgain(): void
    {
        $this->decide('exclude');
        $this->decide('balance');
        $this->decide('reset');
        self::assertNotContains('reverse', $this->review->plan($this->company, $this->refund)->choices);
    }

    public function testReversalCannotBecomeIncomeByEditingItsCategory(): void
    {
        $this->decide('reverse');
        $this->decide('reset');
        $doc = $this->review->plan($this->company, $this->refund)->reversal;
        self::assertNotNull($doc);
        $category = (new PLCategory(Uuid::uuid7()->toString(), $doc->getCompany()))->setName('Продажи')->setFlow(PLFlow::INCOME);
        $this->em->persist($category);
        $this->em->flush();
        $doc->getOperations()->get(0)?->setCategory($category);
        $this->expectException(\DomainException::class);
        self::getContainer()->get(\App\Finance\Application\UpdateManualDocumentAction::class)($doc, $doc->getStatus(), $doc->getDate());
    }

    public function testRejectChangedPreview(): void
    {
        $this->expectException(\DomainException::class);
        $this->decide('reverse', 'stale');
    }

    public function testOtherCompanyCannotSeePair(): void
    {
        $this->expectException(\DomainException::class);
        $this->review->plan(Uuid::uuid7()->toString(), $this->refund);
    }
}
