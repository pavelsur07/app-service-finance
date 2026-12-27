<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance;

use App\Finance\Application\Service\PLAudit;
use App\Finance\Enum\PLCategoryType;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use PHPUnit\Framework\TestCase;

final class PLAuditTest extends TestCase
{
    public function testNewKpiUnderSummingParentCannotReadThatParent(): void
    {
        $total = PLCategoryBuilder::aPLCategory()->withCode('TOTAL')->withType(PLCategoryType::SUBTOTAL)->build();
        $repo = $this->createMock(\App\Finance\Repository\PLCategoryRepository::class);
        $details = new \App\Finance\Application\Service\PLAuditDetails(new PLAudit(), new \App\Finance\Report\PlReportCalculator($repo, new \App\Finance\Facts\InMemoryFactsProvider([])));
        $draft = $details->formula($total->getCompany(), [$total], null, 'TOTAL+1', 'K', (string) $total->getId(), 'KPI');
        self::assertContains('cycle', array_column($draft['issues'], 'kind'));
        self::assertEmpty($total->getChildren());
    }

    public function testDraftReplacesChildRollupAndProbeFlagsRatios(): void
    {
        $leaf = PLCategoryBuilder::aPLCategory()->withCode('REV')->build();
        $total = PLCategoryBuilder::aPLCategory()->withCode('TOTAL')->withType(PLCategoryType::SUBTOTAL)->build();
        $ratio = PLCategoryBuilder::aPLCategory()->withType(PLCategoryType::KPI)->withParent($total)->build()->setFormula('SAFE_DIV(TOTAL, REV)');
        $fx = PLCategoryBuilder::aPLCategory()->withType(PLCategoryType::KPI)->build()->setFormula('FX_DIFFERENCE');
        $repo = $this->createMock(\App\Finance\Repository\PLCategoryRepository::class);
        $details = new \App\Finance\Application\Service\PLAuditDetails(new PLAudit(), new \App\Finance\Report\PlReportCalculator($repo, new \App\Finance\Facts\InMemoryFactsProvider([])));
        $tree = [$leaf, $total, $ratio, $fx];
        $draft = $details->formula($leaf->getCompany(), $tree, $total, 'REV', 'TOTAL');
        self::assertSame([], $draft['issues']);
        self::assertSame([$leaf->getId()], $draft['inputs'][$total->getId()]);
        $total->setFormula('REV');
        $result = $details->explain($leaf->getCompany(), $tree, $leaf);
        self::assertSame(1.0, $result['effect'][$total->getId()]);
        self::assertArrayNotHasKey($ratio->getId(), $result['effect']);
        self::assertContains($ratio->getId(), $result['conditional']);
    }

    public function testProbeUsesOnlySuppliedTree(): void
    {
        $leaf = PLCategoryBuilder::aPLCategory()->build();
        $repo = $this->createMock(\App\Finance\Repository\PLCategoryRepository::class);
        $repo->expects(self::never())->method('findBy');
        $calc = new \App\Finance\Report\PlReportCalculator($repo, new \App\Finance\Facts\InMemoryFactsProvider([]));
        $details = new \App\Finance\Application\Service\PLAuditDetails(new PLAudit(), $calc);
        self::assertSame([], $details->explain($leaf->getCompany(), [$leaf], $leaf)['effect']);
    }

    public function testAudit(): void
    {
        $a = PLCategoryBuilder::aPLCategory()->withName('Итог')->withType(PLCategoryType::SUBTOTAL)->withCode('TOTAL')->build();
        $b = PLCategoryBuilder::aPLCategory()->withName('Сбор')->withParent($a)->withCode('FEE')->build();
        $c = PLCategoryBuilder::aPLCategory()->withName('Сбор!')->withType(PLCategoryType::KPI)->withCode('K')->build()->setFormula('TOTAL * TAX_RATE');
        $audit = new PLAudit();
        $result = $audit->inspect([$a, $b, $c]);
        self::assertSame('Итог / Сбор', $result['paths'][$b->getId()]);
        self::assertSame([$a->getId()], $result['inputs'][$c->getId()]);
        self::assertSame(['duplicate'], array_column($result['issues'], 'kind'));
        $a->setFormula('K');
        self::assertContains('cycle', array_column($audit->inspect([$a, $b, $c])['issues'], 'kind'));
        foreach (['INVALID + 1' => 'unknown', 'SAFE_DIV(1)' => 'syntax', 'BAD(1)' => 'syntax', '3 +' => 'syntax', '1.2.3' => 'syntax'] as $formula => $kind) {
            $c->setFormula($formula);
            self::assertContains($kind, array_column($audit->inspect([$a, $b, $c])['issues'], 'kind'));
        }
    }
}
