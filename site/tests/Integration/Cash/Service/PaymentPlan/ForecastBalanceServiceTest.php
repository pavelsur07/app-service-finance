<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\PaymentPlan\ForecastBalanceService;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Infrastructure\Query\PaymentCalendarQuery;
use App\Cash\Repository\Accounts\MoneyAccountDailyBalanceRepository;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Company\Entity\Company;
use App\Tests\Integration\Cash\Application\CashTransferFixtures;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

final class ForecastBalanceServiceTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    public function testRubleForecastExcludesForeignCurrencyAndKeepsGapAfterRecovery(): void
    {
        [$company, $rub, $usd] = $this->fixture('RUB', 'USD', withCategories: false);
        [$otherCompany, $otherAccount] = $this->fixture('RUB', 'RUB', withCategories: false);
        $day = new \DateTimeImmutable('today');
        $tomorrow = $day->modify('+1 day');
        $rub->setOpeningBalance('1000.00')->setOpeningBalanceDate($day);
        $usd->setOpeningBalance('100.00')->setOpeningBalanceDate($day);
        $otherAccount->setOpeningBalance('9999.00')->setOpeningBalanceDate($day);

        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Платежи');
        $outflow = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $day, '1050.00');
        $inflow = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $tomorrow, '51.00');
        $inflow->setType(PaymentPlanType::INFLOW)->setMoneyAccount($rub);
        $usdPlan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $day, '10.00');
        $usdPlan->setMoneyAccount($usd)->setStatus(PaymentPlanStatus::APPROVED);
        foreach ([$category, $outflow, $inflow, $usdPlan] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $recalculator = self::getContainer()->get(DailyBalanceRecalculator::class);
        $recalculator->recalcRange($company, $day, $day);
        $recalculator->recalcRange($otherCompany, $day, $day);

        $service = self::getContainer()->get(ForecastBalanceService::class);
        $forecast = $service->buildForecast($company, $day, $tomorrow);
        self::assertSame('1000.00', $forecast->openingBalance);
        self::assertSame(['-50.00', '1.00'], array_values($forecast->series));
        self::assertTrue($forecast->hasGap);
        self::assertSame('1.00', $forecast->closingForecast);
        self::assertSame('1051.00', $service->buildForecast($company, $day, $tomorrow, $rub)->closingForecast);
        self::assertNull($service->buildForecast($company, $day, $tomorrow, $usd)->closingForecast);
        self::assertNull($service->buildForecast($company, $day, $tomorrow, $otherAccount)->closingForecast);

        $query = self::getContainer()->get(PaymentCalendarQuery::class);
        $context = $query($company, $day, $tomorrow, [
            'from' => $day->format('Y-m-d'), 'to' => $tomorrow->format('Y-m-d'),
            'account_id' => (string) $otherAccount->getId(), 'category_id' => '', 'counterparty_id' => '', 'status' => '',
        ]);
        self::assertNull($context['forecast']->closingForecast);
        self::assertSame([], $context['forecastSeries']);
    }

    public function testForecastReadsPlansAndOpeningBalanceFromSameSnapshot(): void
    {
        [$company, $rub] = $this->fixture('RUB', 'RUB', withCategories: false);
        $day = new \DateTimeImmutable('today');
        $rub->setOpeningBalance('800.00')->setOpeningBalanceDate($day);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $day, '500.00');
        $plan->setStatus(PaymentPlanStatus::APPROVED);
        $this->em->persist($category);
        $this->em->persist($plan);
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $day, $day);

        $writer = DriverManager::getConnection($this->connection->getParams());
        $repo = new class(self::getContainer()->get(ManagerRegistry::class), $writer, $plan, $rub) extends PaymentPlanRepository {
            public function __construct(ManagerRegistry $registry, private readonly Connection $writer, private readonly PaymentPlan $plan, private readonly MoneyAccount $rub)
            {
                parent::__construct($registry);
            }

            public function sumRubForecastByDay(Company $company, \DateTimeInterface $from, \DateTimeInterface $to, ?MoneyAccount $account = null): array
            {
                $days = parent::sumRubForecastByDay($company, $from, $to, $account);
                $this->writer->transactional(function (): void {
                    $this->writer->executeStatement("UPDATE payment_plan SET status = 'PAID' WHERE id = ?", [$this->plan->getId()]);
                    $this->writer->executeStatement('UPDATE money_account_daily_balance SET opening_balance = 300.00 WHERE money_account_id = ?', [$this->rub->getId()]);
                });

                return $days;
            }
        };
        try {
            $service = new ForecastBalanceService(self::getContainer()->get(MoneyAccountDailyBalanceRepository::class), $repo, $this->connection);
            $forecast = $service->buildForecast($company, $day, $day);
            self::assertSame('800.00', $forecast->openingBalance);
            self::assertSame('300.00', $forecast->closingForecast);

            $updated = self::getContainer()->get(ForecastBalanceService::class)->buildForecast($company, $day, $day);
            self::assertSame('300.00', $updated->openingBalance);
            self::assertSame('300.00', $updated->closingForecast);
        } finally {
            $writer->close();
        }
    }

    public function testInvalidLegacyPlanDoesNotTurnExpenseIntoIncome(): void
    {
        [$company, $rub] = $this->fixture('RUB', 'RUB', withCategories: false);
        $day = new \DateTimeImmutable('today');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Платежи');
        $badPlan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $day, '-50.00');
        $goodPlan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $day, '100.00');
        $badPlan->setMoneyAccount($rub);
        foreach ([$category, $badPlan, $goodPlan] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $service = self::getContainer()->get(ForecastBalanceService::class);
        $forecast = $service->buildForecast($company, $day, $day);
        self::assertNull($forecast->closingForecast);
        self::assertSame([], $forecast->series);
    }
}
