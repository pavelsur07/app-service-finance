<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Infrastructure\Query\PaymentTimelineQuery;
use App\Tests\Integration\Cash\Application\CashTransferFixtures;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Ramsey\Uuid\Uuid;

final class PaymentTimelineTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    public function testTimelineAndGap(): void
    {
        [$company, $a, $b] = $this->fixture('RUB', 'RUB', false);
        $today = new \DateTimeImmutable('2026-10-21');
        $a->setOpeningBalanceDate($today)->setOpeningBalance('644781.30');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Платежи');
        $this->em->persist($category);
        $plans = [];
        foreach ([
            [-2, '-9870.50'], [-1, '240000'], [0, '-210000'], [1, '-38000'], [1, '-54000'], [1, '-21500'],
            [2, '130500'], [3, '-12000'], [4, '150000'], [6, '-64300'], [7, '-392000'], [8, '-148500'],
            [9, '-340000'], [10, '85000'], [13, '400000'], [15, '-120000'],
        ] as [$days, $amount]) {
            $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today->modify("$days days"), ltrim($amount, '-'));
            $plan->setType(str_starts_with($amount, '-') ? PaymentPlanType::OUTFLOW : PaymentPlanType::INFLOW);
            $plan->setMoneyAccount($a);
            $this->em->persist($plan);
            $plans[] = $plan;
        }
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $today, $today);
        $query = self::getContainer()->get(PaymentTimelineQuery::class);
        $result = $query($company, $today, $today, $today);
        self::assertSame('424910.80', $result['series']['2026-10-21']);
        self::assertSame('644781.30', $result['current']);
        self::assertSame('2026-10-29', $result['gap']['start']);
        self::assertSame('2026-11-03', $result['gap']['end']);
        self::assertSame(['date' => '2026-10-30', 'amount' => '-364889.20'], $result['gap']['worst']);
        self::assertSame($result['closing'], bcsub(bcadd($result['opening'], $result['inflow'], 2), $result['outflow'], 2));
        self::assertNull($query($company, $today, $today, $today, [(string) $b->getId()])['gap']);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        $counts = [];
        foreach ([14, 56] as $days) {
            $this->extraAccount($company, 'RUB');
            $queries->reset();
            $query($company, $today, $today->modify("+$days days"), $today);
            $counts[] = count($queries->getData()['default']);
        }
        self::assertGreaterThan(0, $counts[0]);
        self::assertSame($counts[0], $counts[1]);
    }

    public function testAccountOpeningIsNotIncome(): void
    {
        [$company, $account] = $this->fixture('RUB', 'RUB', false);
        $start = new \DateTimeImmutable('2026-10-19');
        $end = $start->modify('+1 day');
        $account->setOpeningBalanceDate($end)->setOpeningBalance('100.00');
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $start, $end);
        $data = self::getContainer()->get(PaymentTimelineQuery::class)($company, $start, $end, $end->modify('+1 day'));
        self::assertSame('0.00', $data['opening']);
        self::assertSame('0.00', $data['inflow']);
        self::assertSame('100.00', $data['adjustment']);
        self::assertSame('100.00', $data['closing']);
    }
}
