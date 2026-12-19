<?php

declare(strict_types=1);

namespace App\Tests\Integration\Finance\Facts;

use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Finance\Entity\PLCategory;
use App\Finance\Entity\PLDailyTotal;
use App\Finance\Enum\PLFlow;
use App\Finance\Facts\PLDailyTotalFactsProvider;
use App\Finance\Report\PlReportCalculator;
use App\Finance\Report\PlReportPeriod;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class PLDailyTotalFactsProviderTest extends IntegrationTestCase
{
    public function testValueCanBeFilteredByProjectAndResponsibilityCenter(): void
    {
        $owner = UserBuilder::aUser()
            ->withEmail('pl-facts-cfo@example.test')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withOwner($owner)
            ->withName('P&L facts CFO')
            ->build();

        $projectA = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Project A');
        $projectAChild = (new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Project A child'))
            ->setParent($projectA);
        $projectA->getChildren()->add($projectAChild);
        $projectB = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Project B');
        $centerA = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_A', 'CFO A');
        $centerB = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_B', 'CFO B');
        $category = (new PLCategory(Uuid::uuid4()->toString(), $company))
            ->setName('Revenue')
            ->setCode('REV_CFO')
            ->setFlow(PLFlow::INCOME);

        foreach ([$owner, $company, $projectA, $projectAChild, $projectB, $centerA, $centerB, $category] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $projectA, $centerA));
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $projectA, $centerB));
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $projectB, $centerA));

        $this->persistTotal($company, $projectA, $category, '100.00', $centerA->getId());
        $this->persistTotal($company, $projectA, $category, '40.00', $centerB->getId());
        $this->persistTotal($company, $projectA, $category, '5.00', null);
        $this->persistTotal($company, $projectAChild, $category, '10.00', $centerA->getId());
        $this->persistTotal($company, $projectB, $category, '7.00', $centerA->getId());
        $this->em->flush();

        /** @var PLDailyTotalFactsProvider $facts */
        $facts = self::getContainer()->get(PLDailyTotalFactsProvider::class);
        $period = PlReportPeriod::forRange(
            new \DateTimeImmutable('2026-07-01'),
            new \DateTimeImmutable('2026-07-31'),
        );

        self::assertSame(155.0, $facts->value($company, $period, $category, $projectA));
        self::assertSame(110.0, $facts->value($company, $period, $category, $projectA, $centerA->getId()));
        self::assertSame(40.0, $facts->value($company, $period, $category, $projectA, $centerB->getId()));
        self::assertSame(117.0, $facts->value($company, $period, $category, null, $centerA->getId()));
        self::assertSame(
            150.0,
            $facts->value($company, $period, $category, [$projectA, $projectAChild], [$centerA->getId(), $centerB->getId()]),
        );
        self::assertSame(
            117.0,
            $facts->value($company, $period, $category, [$projectA, $projectB], [$centerA->getId()]),
        );
        self::assertSame(0.0, $facts->value($company, $period, $category, []));
        self::assertSame(0.0, $facts->value($company, $period, $category, null, []));
    }

    /**
     * Регрессия: статья ввода без кода показывала в отчёте ОПиУ 0, хотя строки регистра у неё есть, —
     * факт искался по коду статьи.
     */
    public function testReportReadsLeafWithoutCode(): void
    {
        $owner = UserBuilder::aUser()
            ->withEmail('pl-facts-no-code@example.test')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withOwner($owner)
            ->withName('P&L facts without code')
            ->build();
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Project');
        $category = (new PLCategory(Uuid::uuid4()->toString(), $company))
            ->setName('Подписки на сервисы')
            ->setFlow(PLFlow::EXPENSE);

        foreach ([$owner, $company, $project, $category] as $entity) {
            $this->em->persist($entity);
        }
        $total = new PLDailyTotal(Uuid::uuid4()->toString(), $company, $project, new \DateTimeImmutable('2026-07-18'), $category);
        $total->setAmountIncome('0.00')->setAmountExpense('189.00');
        $this->em->persist($total);
        $this->em->flush();

        /** @var PlReportCalculator $calculator */
        $calculator = self::getContainer()->get(PlReportCalculator::class);
        $result = $calculator->calculate($company, PlReportPeriod::forMonth(new \DateTimeImmutable('2026-07-01')));

        $values = [];
        foreach ($result->rows as $row) {
            $values[$row->id] = $row->rawValue;
        }
        self::assertSame(-189.0, $values[$category->getId()] ?? null);
    }

    private function persistTotal(
        Company $company,
        ProjectDirection $project,
        PLCategory $category,
        string $income,
        ?string $responsibilityCenterId,
    ): void {
        $total = new PLDailyTotal(
            Uuid::uuid4()->toString(),
            $company,
            $project,
            new \DateTimeImmutable('2026-07-18'),
            $category,
        );
        $total
            ->setAmountIncome($income)
            ->setAmountExpense('0.00')
            ->setResponsibilityCenterId($responsibilityCenterId);

        $this->em->persist($total);
    }
}
