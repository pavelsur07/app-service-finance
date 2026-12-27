<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance\Report;

use App\Company\Entity\Company;
use App\Finance\Report\PlReportCalculator;
use App\Finance\Report\PlReportPeriod;
use App\Finance\Repository\PLCategoryRepository;
use App\Tests\Unit\Finance\Report\Fixtures\MiniTreeFactory;
use PHPUnit\Framework\TestCase;

final class PLAdviceFormulaTest extends TestCase
{
    public function testExpenseShareOnRegisterSnapshot(): void
    {
        $company = $this->createStub(Company::class);
        $tree = array_values(MiniTreeFactory::build($company));
        $tree[1]->setCode('REV');
        $tree[3]->setCode('RENT');
        $tree[5]->setFormula('SAFE_DIV(-RENT,REV)');
        foreach (['100' => '20.0 %', '0' => '0.0 %'] as $income => $expected) {
            $facts = new \App\Finance\Facts\PLSnapshotFacts([
                new \App\Finance\Application\DTO\PLRegisterRow('2026-03-01', $tree[1]->getId(), 'project', null, (string) $income, '0'),
                new \App\Finance\Application\DTO\PLRegisterRow('2026-03-01', $tree[3]->getId(), 'project', null, '0', '20'),
            ]);
            $calculator = new PlReportCalculator($this->createStub(PLCategoryRepository::class), $facts);
            $result = $calculator->withTree($tree)->calculate($company, PlReportPeriod::forMonth(new \DateTimeImmutable('2026-03-01')));
            self::assertSame($expected, array_column($result->rows, 'formatted', 'code')['MARGIN_PCT']);
        }
    }
}
