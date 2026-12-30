<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\PaymentPlan\ForecastBalanceService;
use App\Cash\Application\Service\PaymentPlan\TimelineRubValuation;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Infrastructure\Query\CashReportQuery;
use App\Cash\Infrastructure\Query\FxRateStore;
use App\Cash\Infrastructure\Query\PaymentTimelineQuery;
use App\Company\Entity\Company;
use App\Tests\Integration\Cash\Application\CashTransferFixtures;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Прогноз ленты в рублях: факт, просроченные планы, границы периода, чужая валюта, единый снимок. */
final class PaymentForecastTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    public function testFactsAndOverduePlansAcrossPeriodBoundaries(): void
    {
        [$company, $rub] = $this->fixture('RUB', 'RUB', false);
        $today = new \DateTimeImmutable('2026-12-16');
        $yesterday = $today->modify('-1 day');
        $tomorrow = $today->modify('+1 day');
        $later = $today->modify('+2 days');
        $rub->setOpeningBalance('100.00')->setOpeningBalanceDate($yesterday);
        $category = $this->article($company);
        $this->em->persist(new CashTransaction(Uuid::uuid7()->toString(), $company, $rub, CashDirection::OUTFLOW, '110.00', 'RUB', $yesterday));
        $this->em->persist(new CashTransaction(Uuid::uuid7()->toString(), $company, $rub, CashDirection::INFLOW, '100.00', 'RUB', $today));
        $old = $this->plan($category, $today->modify('-40 days'), '30.50')->setMoneyAccount($rub)->setStatus(PaymentPlanStatus::APPROVED);
        $this->plan($category, $yesterday, '10.00')->setStatus(PaymentPlanStatus::PLANNED);
        $receipt = $this->plan($category, $yesterday, '50.00')->setType(PaymentPlanType::INFLOW);
        $this->plan($category, $tomorrow, '5.00');
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $yesterday, $today);

        // Просроченные платежи (40.50) вычтены сегодня, просроченное поступление не учтено.
        $data = $this->forecast($company, $yesterday, $tomorrow, $today);
        self::assertSame(['-10.00', '49.50', '44.50'], $this->days($data, $yesterday, $tomorrow));
        self::assertNull($data['gap']);

        $past = $this->forecast($company, $yesterday, $yesterday, $today);
        self::assertSame(['100.00', '-10.00'], [$past['opening'], $past['closing']]);
        self::assertSame('59.50', $this->forecast($company, $today, $tomorrow, $today, $rub)['closing']);

        $receipt->setPlannedAt($later);
        $this->em->flush();
        $future = $this->forecast($company, $later, $later, $today);
        self::assertSame(['44.50', '94.50'], [$future['opening'], $future['closing']]);
        $old->setAmount('-1.00');
        $this->em->flush();
        $broken = $this->forecast($company, $today, $today, $today);
        self::assertSame('В периоде есть плановые платежи с отрицательной суммой.', $broken['unavailableReason']);
        self::assertArrayNotHasKey('closing', $broken);
    }

    public function testFridayIncludesPaidTuesdayExpense(): void
    {
        [$company, $rub] = $this->fixture('RUB', 'RUB', false);
        $monday = new \DateTimeImmutable('2026-12-14');
        $tuesday = $monday->modify('+1 day');
        $today = $monday->modify('+2 days');
        $friday = $monday->modify('+4 days');
        $rub->setOpeningBalance('1000.00')->setOpeningBalanceDate($monday);
        $category = $this->article($company);
        $this->plan($category, $tuesday, '300.00')->setMoneyAccount($rub)->setStatus(PaymentPlanStatus::PAID);
        $this->em->persist(new CashTransaction(Uuid::uuid7()->toString(), $company, $rub, CashDirection::OUTFLOW, '300.00', 'RUB', $tuesday));
        $this->plan($category, $friday, '500.00');
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $monday, $today);

        $data = $this->forecast($company, $monday, $friday, $today);
        self::assertSame(['1000.00', '700.00', '700.00', '700.00', '200.00'], $this->days($data, $monday, $friday));
        self::assertSame('200.00', $data['closing']);
    }

    public function testRubleForecastExcludesForeignCurrencyAndKeepsGapAfterRecovery(): void
    {
        [$company, $rub, $usd] = $this->fixture('RUB', 'USD', withCategories: false);
        [$otherCompany, $otherAccount] = $this->fixture('RUB', 'RUB', withCategories: false);
        $day = new \DateTimeImmutable('today');
        $tomorrow = $day->modify('+1 day');
        $rub->setOpeningBalance('1000.00')->setOpeningBalanceDate($day);
        $usd->setOpeningBalance('100.00')->setOpeningBalanceDate($day);
        $otherAccount->setOpeningBalance('9999.00')->setOpeningBalanceDate($day);
        $category = $this->article($company);
        $this->plan($category, $day, '1050.00');
        $this->plan($category, $tomorrow, '51.00')->setType(PaymentPlanType::INFLOW)->setMoneyAccount($rub);
        $this->plan($category, $day, '10.00')->setMoneyAccount($usd)->setStatus(PaymentPlanStatus::APPROVED);
        $this->em->flush();
        $recalculator = self::getContainer()->get(DailyBalanceRecalculator::class);
        $recalculator->recalcRange($company, $day, $day);
        $recalculator->recalcRange($otherCompany, $day, $day);

        $data = $this->forecast($company, $day, $tomorrow, $day);
        self::assertSame(['1000.00', '1.00'], [$data['opening'], $data['closing']]);
        self::assertSame(['-50.00', '1.00'], $this->days($data, $day, $tomorrow));
        self::assertSame(['date' => $day->format('Y-m-d'), 'amount' => '-50.00'], $data['gap']['worst']);
        self::assertSame('1051.00', $this->forecast($company, $day, $tomorrow, $day, $rub)['closing']);
        $this->expectException(NotFoundHttpException::class);
        $this->forecast($company, $day, $tomorrow, $day, $otherAccount);
    }

    public function testForecastReadsPlansAndBalancesFromOneSnapshot(): void
    {
        [$company, $rub] = $this->fixture('RUB', 'RUB', withCategories: false);
        $day = new \DateTimeImmutable('today');
        $rub->setOpeningBalance('800.00')->setOpeningBalanceDate($day);
        $category = $this->article($company);
        $plan = $this->plan($category, $day, '500.00')->setStatus(PaymentPlanStatus::APPROVED);
        $canceled = $this->plan($category, $day, '1.00')->setStatus(PaymentPlanStatus::PLANNED);
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $day, $day);

        // Другое соединение оплачивает один план и отменяет другой между чтением остатков и чтением планов.
        $writer = DriverManager::getConnection($this->connection->getParams());
        $reader = new class($this->connection->getParams(), $this->connection->getDriver(), $this->connection->getConfiguration()) extends Connection {
            public ?\Closure $afterBalances = null;

            public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
            {
                $rows = parent::fetchAllAssociative($query, $params, $types);
                if (null !== $this->afterBalances && str_contains($query, 'money_account_daily_balance')) {
                    ($this->afterBalances)();
                    $this->afterBalances = null;
                }

                return $rows;
            }
        };
        $reader->afterBalances = static function () use ($writer, $plan, $canceled, $rub): void {
            $writer->transactional(static function () use ($writer, $plan, $canceled, $rub): void {
                $writer->executeStatement("UPDATE payment_plan SET status = 'PAID' WHERE id = ?", [$plan->getId()]);
                $writer->executeStatement("UPDATE payment_plan SET status = 'CANCELED' WHERE id = ?", [$canceled->getId()]);
                $writer->executeStatement('UPDATE money_account_daily_balance SET closing_balance = 300.00 WHERE money_account_id = ?', [$rub->getId()]);
            });
        };
        $query = new PaymentTimelineQuery(
            $reader,
            new ForecastBalanceService($reader),
            new FxRateStore($reader),
            self::getContainer()->get(TimelineRubValuation::class),
            self::getContainer()->get(CashReportQuery::class),
        );
        try {
            $during = $query($company, $day, $day, $day, [], 'RUB');
            self::assertNull($reader->afterBalances, 'Оплата прошла во время чтения.');
            $after = $query($company, $day, $day, $day, [], 'RUB');
        } finally {
            $reader->close();
            $writer->close();
        }
        self::assertSame(['800.00', '299.00', []], [$during['current'], $during['closing'], $during['outside']]);
        self::assertContains($canceled->getId(), array_column($during['plans'], 'id'));
        self::assertSame(['300.00', '300.00', [$canceled->getId()]], [$after['current'], $after['closing'], array_column($after['outside'], 'id')]);
        self::assertNotContains($canceled->getId(), array_column($after['plans'], 'id'));
    }

    private function article(Company $company): CashflowCategory
    {
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $this->em->persist($category);

        return $category;
    }

    private function plan(CashflowCategory $category, \DateTimeImmutable $date, string $amount): PaymentPlan
    {
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $category->getCompany(), $category, $date, $amount);
        $this->em->persist($plan);

        return $plan;
    }

    /** @return array<string, mixed> */
    private function forecast(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today, ?MoneyAccount $account = null): array
    {
        return self::getContainer()->get(PaymentTimelineQuery::class)($company, $from, $to, $today, null === $account ? [] : [(string) $account->getId()], 'RUB');
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function days(array $data, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return array_values(array_filter($data['series'], static fn (string $date): bool => $date >= $from->format('Y-m-d') && $date <= $to->format('Y-m-d'), \ARRAY_FILTER_USE_KEY));
    }
}
