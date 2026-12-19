<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance\Report;

use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Facts\FactsProviderInterface;
use App\Finance\Report\PlReportCalculator;
use App\Finance\Report\PlReportPeriod;
use App\Finance\Repository\PLCategoryRepository;
use App\Tests\Unit\Finance\Report\Fixtures\MiniTreeFactory;
use PHPUnit\Framework\TestCase;

final class PlReportCalculatorTest extends TestCase
{
    public function testMiniTreeCalculation(): void
    {
        $company = $this->createMock(Company::class);

        // Репозиторий вернёт фикстуру in-memory
        $repo = $this->createMock(PLCategoryRepository::class);
        $tree = MiniTreeFactory::build($company);
        $repo->method('findBy')->willReturn($tree);

        // Факты: REV_WB = 500, COGS = 100
        $facts = new class implements FactsProviderInterface {
            public function value(
                Company $company,
                PlReportPeriod $period,
                \App\Finance\Entity\PLCategory $category,
                ProjectDirection|array|null $projectDirection = null,
                string|array|null $responsibilityCenterId = null,
            ): float {
                return match ($category->getCode()) {
                    'REV_WB' => 500.0,
                    'COGS' => 100.0,
                    default => 0.0,
                };
            }
        };

        $calc = new PlReportCalculator($repo, $facts);
        $res = $calc->calculate($company, PlReportPeriod::forMonth(new \DateTimeImmutable('2025-01-01')));

        $map = [];
        foreach ($res->rows as $r) {
            $map[$r->code ?? $r->id] = $r->rawValue;
        }

        $this->assertSame(500.0, $map['REV_TOTAL']);        // subtotal по детям
        $this->assertSame(100.0, $map['VAR_COSTS_TOTAL']);  // subtotal по детям
        $this->assertSame(400.0, $map['MARGIN']);           // KPI: 500 - 100
        $this->assertEquals(0.8, $map['MARGIN_PCT'], '', 1e-6); // SAFE_DIV(400, 500) = 0.8
    }

    public function testPassesResponsibilityCenterFilterToFacts(): void
    {
        $company = $this->createMock(Company::class);
        $project = new ProjectDirection('11111111-1111-1111-1111-000000000001', $company, 'Project');
        $responsibilityCenterId = '22222222-2222-2222-2222-000000000002';

        $repo = $this->createMock(PLCategoryRepository::class);
        $repo->method('findBy')->willReturn(MiniTreeFactory::build($company));

        $calls = [];
        $facts = new class($calls) implements FactsProviderInterface {
            private array $calls;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function value(
                Company $company,
                PlReportPeriod $period,
                \App\Finance\Entity\PLCategory $category,
                ProjectDirection|array|null $projectDirection = null,
                string|array|null $responsibilityCenterId = null,
            ): float {
                $this->calls[] = [
                    'code' => $category->getCode(),
                    'projectDirection' => $projectDirection,
                    'responsibilityCenterId' => $responsibilityCenterId,
                ];

                return match ($category->getCode()) {
                    'REV_WB' => 500.0,
                    'COGS' => 100.0,
                    default => 0.0,
                };
            }
        };

        $calc = new PlReportCalculator($repo, $facts);
        $calc->calculate($company, PlReportPeriod::forMonth(new \DateTimeImmutable('2025-01-01')), $project, $responsibilityCenterId);

        self::assertNotEmpty($calls);
        foreach ($calls as $call) {
            self::assertSame($project, $call['projectDirection']);
            self::assertSame($responsibilityCenterId, $call['responsibilityCenterId']);
        }
    }

    public function testWithFactsReadsGivenFactsInsteadOfRegister(): void
    {
        $company = $this->createMock(Company::class);
        $repo = $this->createMock(PLCategoryRepository::class);
        $repo->method('findBy')->willReturn(MiniTreeFactory::build($company));

        $register = $this->createMock(FactsProviderInterface::class);
        $register->expects(self::never())->method('value');

        $calc = (new PlReportCalculator($repo, $register))
            ->withFacts(new \App\Finance\Facts\InMemoryFactsProvider(['REV_WB' => 300.0, 'COGS' => 120.0]));
        $res = $calc->calculate($company, PlReportPeriod::forMonth(new \DateTimeImmutable('2025-01-01')));

        $map = [];
        foreach ($res->rows as $r) {
            $map[$r->code ?? $r->id] = $r->rawValue;
        }
        self::assertSame(180.0, $map['MARGIN']);
    }
}
