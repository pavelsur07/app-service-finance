<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Infrastructure;

use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Entity\Review\CashCategoryReviewItem;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategorySource;
use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\CashAutoRuleQualityQuery;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class CashAutoRuleQualityQueryTest extends IntegrationTestCase
{
    public function testPlaceholderCategoriesAreExcludedAndDeletedOrdinaryCategoryStillCounts(): void
    {
        $user = UserBuilder::aUser()->withIndex(14032)->build();
        $company = CompanyBuilder::aCompany()->withIndex(14032)->withOwner($user)->build();
        $companyId = (string) $company->getId();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build();
        $legacy = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Не распределено')->setCode(CashflowCategory::SYSTEM_UNALLOCATED);
        $current = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Без статьи')->markAsSystem(CashflowCategory::CODE_UNALLOCATED);
        $ordinary = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Аренда');
        foreach ([$user, $company, $account, $tx, $legacy, $current, $ordinary] as $entity) {
            $this->em->persist($entity);
        }

        $ruleId = Uuid::uuid7()->toString();
        foreach ([$legacy, $current, $ordinary] as $index => $category) {
            $at = new \DateTimeImmutable(sprintf('2026-11-0%d 10:00:00', $index + 1));
            $this->em->persist(new AuditLog($companyId, CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, [
                'autoRules' => ['cashflowCategory' => ['id' => $ruleId, 'revision' => $index + 1]],
                'changes' => ['cashflowCategory' => ['before' => null, 'after' => $category->getId()]],
            ], createdAt: $at));
            $this->em->persist(new AuditLog($companyId, CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, [
                'splits' => [[['category' => $category->getId()]], []],
            ], (string) $user->getId(), $at->modify('+1 minute')));
        }
        $this->em->flush();
        $this->em->remove($ordinary);
        $this->em->flush();

        $period = CashAutoRuleQualityPeriod::fromStrings('2026-11-01', '2026-11-03');
        $query = self::getContainer()->get(CashAutoRuleQualityQuery::class);
        $revisions = $query->summarize($companyId, [$ruleId], $period)[$ruleId];
        self::assertSame([3], array_keys($revisions));
        self::assertSame(1, $revisions[3]->assigned);
        self::assertSame(1, $revisions[3]->corrected);
        self::assertSame(0, $query->operations($companyId, $ruleId, 1, CashAutoRuleQualityMetric::ASSIGNED, $period, 1)->getNbResults());
        self::assertSame(0, $query->operations($companyId, $ruleId, 2, CashAutoRuleQualityMetric::CORRECTED, $period, 1)->getNbResults());
    }

    public function testOnlyImmediatelyPrecedingRevisionGetsCreditForHumanCategoryChange(): void
    {
        $user = UserBuilder::aUser()->withIndex(14031)->build();
        $company = CompanyBuilder::aCompany()->withIndex(14031)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build();
        foreach ([$user, $company, $account, $tx] as $entity) {
            $this->em->persist($entity);
        }
        $ruleId = Uuid::uuid7()->toString();
        $companyId = (string) $company->getId();
        $txId = (string) $tx->getId();
        $userId = (string) $user->getId();

        $this->em->persist(new AuditLog($companyId, CashTransaction::class, $txId, AuditLogAction::UPDATE, [
            'autoRules' => ['cashflowCategory' => ['id' => $ruleId, 'revision' => 1]],
            'changes' => ['cashflowCategory' => ['before' => null, 'after' => 'rent']],
        ], createdAt: new \DateTimeImmutable('2026-11-01')));
        $this->em->persist(new AuditLog($companyId, CashTransaction::class, $txId, AuditLogAction::UPDATE, [
            'splits' => [[['category' => 'rent', 'amount' => '10']], [['category' => 'rent', 'amount' => '20']]],
        ], $userId, new \DateTimeImmutable('2026-11-02')));
        $this->em->persist(new AuditLog($companyId, CashTransaction::class, $txId, AuditLogAction::UPDATE, [
            'autoRules' => ['cashflowCategory' => ['id' => $ruleId, 'revision' => 2]],
            'changes' => ['cashflowCategory' => ['before' => 'rent', 'after' => 'licence']],
        ], $userId, new \DateTimeImmutable('2026-11-03 00:00:00.100001')));
        $this->em->persist(new AuditLog($companyId, CashTransaction::class, $txId, AuditLogAction::UPDATE, [
            'splits' => [[['category' => 'licence']], [['category' => 'fee']]],
        ], $userId, new \DateTimeImmutable('2026-11-03 00:00:00.200002')));
        // До повышения точности направление перехода в одну секунду неразличимо:
        // ручной fee → rent предшествовал правилу rent → fee.
        $this->em->persist(new AuditLog($companyId, CashTransaction::class, $txId, AuditLogAction::UPDATE, [
            'splits' => [[['category' => 'fee']], [['category' => 'rent']]],
        ], $userId, new \DateTimeImmutable('2026-11-03 10:00:00')));
        $this->em->persist(new AuditLog($companyId, CashTransaction::class, $txId, AuditLogAction::UPDATE, [
            'autoRules' => ['cashflowCategory' => ['id' => $ruleId, 'revision' => 3]],
            'changes' => ['cashflowCategory' => ['before' => 'rent', 'after' => 'fee']],
        ], createdAt: new \DateTimeImmutable('2026-11-03 10:00:00')));
        $this->em->flush();

        $query = self::getContainer()->get(CashAutoRuleQualityQuery::class);
        $period = CashAutoRuleQualityPeriod::fromStrings('2026-11-01', '2026-11-03');
        $rows = $query->summarize($companyId, [$ruleId], $period)[$ruleId];
        self::assertSame([3, 2, 1], array_keys($rows));
        self::assertSame(1, $rows[3]->assigned);
        self::assertSame(0, $rows[3]->corrected);
        self::assertSame(1, $rows[1]->assigned);
        self::assertSame(0, $rows[1]->corrected);
        self::assertSame(1, $rows[2]->assigned);
        self::assertSame(1, $rows[2]->corrected);
        self::assertSame(0, $rows[2]->conflicts);
        self::assertSame([], $query->summarize(Uuid::uuid7()->toString(), [$ruleId], $period));
        self::assertSame([], $query->summarize($companyId, [$ruleId], CashAutoRuleQualityPeriod::fromStrings('2026-11-04', '2026-11-07')));
    }

    public function testSeparatesConfirmedCorrectedUnknownAndUnreviewedAssignments(): void
    {
        $user = UserBuilder::aUser()->withIndex(14032)->build();
        $company = CompanyBuilder::aCompany()->withIndex(14032)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withId(Uuid::uuid7()->toString())->build();
        foreach ([$user, $company, $account, $category] as $entity) {
            $this->em->persist($entity);
        }
        $companyId = (string) $company->getId();
        $userId = (string) $user->getId();
        $ruleId = Uuid::uuid7()->toString();
        $assignmentAt = new \DateTimeImmutable('2026-11-02 12:00:00.100001');
        $reviewAt = new \DateTimeImmutable('2026-11-05 12:00:00');
        $period = CashAutoRuleQualityPeriod::fromStrings('2026-11-01', '2026-11-03');
        $categoryId = (string) $category->getId();

        for ($index = 0; $index < 10; ++$index) {
            $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withId(Uuid::uuid7()->toString())->build();
            $this->em->persist($tx);
            $transactionId = (string) $tx->getId();
            $diff = [
                'autoRules' => ['cashflowCategory' => ['id' => $ruleId, 'revision' => 1]],
                'changes' => ['cashflowCategory' => ['before' => null, 'after' => $categoryId]],
            ];
            $recordedAt = 6 === $index ? new \DateTimeImmutable('2026-11-02 12:00:00') : $assignmentAt;
            $this->em->persist(new AuditLog($companyId, CashTransaction::class, $transactionId, AuditLogAction::UPDATE, $diff, createdAt: $recordedAt));
            if ($index < 3) {
                $this->em->persist(new CashCategoryReviewItem(
                    $companyId, $transactionId, CashCategoryReviewItemKind::SAMPLE, [], CashCategorySource::RULE,
                    $categoryId, $categoryId, false, $userId, $reviewAt,
                ));
            } elseif (3 === $index) {
                $this->em->persist(new AuditLog(
                    $companyId, CashTransaction::class, $transactionId, AuditLogAction::UPDATE,
                    ['cashflowCategory' => [$categoryId, null]], $userId, $reviewAt,
                ));
                $this->em->persist(new AuditLog(
                    $companyId, CashTransaction::class, $transactionId, AuditLogAction::UPDATE,
                    ['splits' => [[['category' => $categoryId]], []]], $userId, $reviewAt,
                ));
            } elseif (4 === $index) {
                $this->em->persist(new AuditLog(
                    $companyId, CashTransaction::class, $transactionId, AuditLogAction::UPDATE,
                    ['cashflowCategory' => [$categoryId, null]], $userId, $assignmentAt,
                ));
            } elseif (5 === $index) {
                $this->em->persist(new AuditLog(
                    $companyId, CashTransaction::class, $transactionId, AuditLogAction::UPDATE,
                    [
                        'aiSuggestion' => ['cashflowCategory' => ['id' => Uuid::uuid7()->toString()]],
                        'changes' => ['cashflowCategory' => ['before' => $categoryId, 'after' => null]],
                    ], createdAt: $reviewAt,
                ));
            } elseif (6 === $index) {
                $this->em->persist(new CashCategoryReviewItem(
                    $companyId, $transactionId, CashCategoryReviewItemKind::SAMPLE, [], CashCategorySource::RULE,
                    $categoryId, $categoryId, false, $userId, $recordedAt,
                ));
            }
        }
        $this->em->flush();

        $query = self::getContainer()->get(CashAutoRuleQualityQuery::class);
        $counts = $query->summarize($companyId, [$ruleId], $period)[$ruleId][1];
        self::assertSame(10, $counts->assigned);
        self::assertSame(3, $counts->confirmed);
        self::assertSame(1, $counts->corrected);
        self::assertSame(2, $counts->unknown);
        self::assertSame(75.0, $counts->verifiedAccuracy());
        self::assertSame(10.0, $counts->correctionRate());
        foreach ([CashAutoRuleQualityMetric::CONFIRMED, CashAutoRuleQualityMetric::CORRECTED, CashAutoRuleQualityMetric::UNKNOWN] as $metric) {
            self::assertSame($counts->{$metric->value}, $query->operations($companyId, $ruleId, 1, $metric, $period, 1)->getNbResults());
        }

        $deleted = $this->em->getConnection()->executeStatement('DELETE FROM cash_category_review_item WHERE company_id = :company AND id = (SELECT min(id::text)::uuid FROM cash_category_review_item WHERE company_id = :company)', ['company' => $companyId]);
        self::assertSame(1, $deleted);
        self::assertSame(2, $query->summarize($companyId, [$ruleId], $period)[$ruleId][1]->confirmed);
    }

    public function testCoverageUsesPaymentDatesAndObservedOutcomesUseEvaluationDates(): void
    {
        $user = UserBuilder::aUser()->withIndex(14034)->build();
        $company = CompanyBuilder::aCompany()->withIndex(14034)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withId(Uuid::uuid7()->toString())->build();
        $ruleId = Uuid::uuid7()->toString();
        $day = new \DateTimeImmutable('2026-11-02');
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withDirection(CashDirection::INFLOW);
        $covered = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($day)->withAmount('1990.00')->build()->setCashflowCategory($category);
        $empty = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($day)->withAmount('10.00')->build();
        $outside = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($day->modify('-1 month'))->withAmount('20.00')->build();
        $imported = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($day)->withAmount('30.00')->build()->setCashflowCategory($category);
        $imported->replaceSplits([new CashTransactionSplit($imported, $category, '30.00', CashTransactionSplitSource::IMPORT)]);
        foreach ([$user, $company, $account, $category, $covered, $empty, $outside, $imported] as $entity) {
            $this->em->persist($entity);
        }
        $companyId = (string) $company->getId();
        $this->em->persist(new AuditLog($companyId, CashTransaction::class, (string) $covered->getId(), AuditLogAction::UPDATE, [
            'autoRules' => ['cashflowCategory' => ['id' => $ruleId, 'revision' => 1]],
            'changes' => ['cashflowCategory' => ['before' => null, 'after' => $category->getId()]],
        ], createdAt: new \DateTimeImmutable('2026-11-05')));
        $this->em->flush();
        $db = $this->em->getConnection();
        foreach ([$empty, $outside] as $transaction) {
            $db->insert('cash_auto_rule_evaluation', [
                'company_id' => $companyId, 'transaction_id' => $transaction->getId(),
                'observed_on' => '2026-11-03', 'matched_rules' => '{}', 'no_category_match' => 'true', 'category_conflict' => 'false',
            ]);
        }
        $db->insert('cash_auto_rule_evaluation', [
            'company_id' => $companyId, 'transaction_id' => $empty->getId(),
            'observed_on' => '2026-11-04', 'matched_rules' => json_encode([$ruleId.':1' => true], \JSON_THROW_ON_ERROR),
            'no_category_match' => 'false', 'category_conflict' => 'true',
        ]);
        $period = CashAutoRuleQualityPeriod::fromStrings('2026-11-01', '2026-11-04');
        $query = self::getContainer()->get(CashAutoRuleQualityQuery::class);
        $row = $query->coverage($companyId, $period)[0];
        self::assertSame(3, $row->eligible);
        self::assertSame(1, $row->covered);
        self::assertSame('2030.00', $row->eligibleAmount);
        self::assertSame(0, $row->unattributed);
        self::assertSame('1990.00', $row->coveredAmount);
        self::assertSame(2, $row->observed);
        self::assertSame(2, $row->noMatch);
        self::assertSame(1, $row->categoryConflict);
        self::assertSame(1, $query->coverageOperations($companyId, $period, CashAutoRuleCoverageMetric::COVERED, 1, 'RUB', CashDirection::INFLOW)->getNbResults());
        self::assertSame(2, $query->coverageOperations($companyId, $period, CashAutoRuleCoverageMetric::NO_MATCH, 1)->getNbResults());
        self::assertSame(0, $query->coverageOperations($companyId, $period, CashAutoRuleCoverageMetric::COVERED, 1, 'USD')->getNbResults());
        self::assertSame(1, $query->summarize($companyId, [$ruleId], $period)[$ruleId][1]->matched);
        self::assertSame('2026-11-03', $query->evaluationObservedSince($companyId)?->format('Y-m-d'));
        self::assertFalse($query->hasCompleteEvaluationWindow($companyId, CashAutoRuleQualityPeriod::fromStrings('2026-11-03', '2026-11-04')));
        self::assertTrue($query->hasCompleteEvaluationWindow($companyId, CashAutoRuleQualityPeriod::fromStrings('2026-11-04', '2026-11-04')));
        self::assertFalse($query->hasCompleteEvaluationWindow($companyId, CashAutoRuleQualityPeriod::fromStrings('2026-11-04', '2026-11-05')));
        self::assertFalse($query->hasCompleteEvaluationWindow($companyId, CashAutoRuleQualityPeriod::fromStrings('2026-11-04', (new \DateTimeImmutable('today'))->format('Y-m-d'))));
    }
}
