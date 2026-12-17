<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\PaymentPlan\ForecastBalanceService;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Infrastructure\Query\PaymentCalendarQuery;
use App\Tests\Integration\Cash\Application\CashTransferFixtures;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class ForecastBalanceServiceTest extends IntegrationTestCase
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
