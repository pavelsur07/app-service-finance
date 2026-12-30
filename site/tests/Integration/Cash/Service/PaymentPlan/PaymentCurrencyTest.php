<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\PaymentPlan\ChangeTimelineAction;
use App\Cash\Application\PaymentPlan\PreviewTimelineAction;
use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Infrastructure\Query\FxRateStore;
use App\Cash\Infrastructure\Query\PaymentTimelineQuery;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Tests\Integration\Cash\Application\CashTransferFixtures;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Ramsey\Uuid\Uuid;

final class PaymentCurrencyTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    public function testUnassignedSeriesAndUndo(): void
    {
        [$company, $rub] = $this->fixture('RUB', 'USD', false);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $this->em->persist($category);
        $this->em->flush();
        $today = new \DateTimeImmutable('2026-10-21');
        $actor = (string) $company->getUser()?->getId();
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        $key = Uuid::uuid7()->toString();
        $input = ['category' => $category->getId(), 'type' => 'OUTFLOW', 'amount' => '100.00', 'date' => '2026-10-21', 'currency' => 'USD'];
        $change($company, $actor, ['action' => 'create', 'key' => $key, 'repeat' => 'WEEKLY', 'until' => '2026-10-28'] + $input, $today);
        $repo = self::getContainer()->get(PaymentPlanRepository::class);
        self::assertSame('0.00', self::getContainer()->get(PaymentTimelineQuery::class)($company, $today, $today->modify('+10 days'), $today, [], 'RUB')['outflow']);
        $edit = ['action' => 'edit', 'ids' => [$key], 'account' => $rub->getId(), 'currency' => 'RUB'] + $input;
        $result = $change($company, $actor, ['confirmCurrency' => true] + $edit, $today);
        $change($company, $actor, ['action' => 'undo', 'token' => $result['undo']], $today);
        foreach ($repo->recurringPlans((string) $company->getId()) as $plan) {
            self::assertSame('USD', $plan->getCurrency());
        }
        $this->expectException(\DomainException::class);
        $change($company, $actor, $edit, $today);
    }

    public function testCurrencyGapSurvivesConsolidationAndTomorrowRateIsIgnored(): void
    {
        [$company, $rub, $usd] = $this->fixture('RUB', 'USD', false);
        $today = new \DateTimeImmutable('2026-10-21');
        $tomorrow = $today->modify('+1 day');
        $rub->setOpeningBalanceDate($today)->setOpeningBalance('20000.00');
        $usd->setOpeningBalanceDate($today)->setOpeningBalance('10.00');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $this->em->persist($category);
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $tomorrow, '110.00');
        $plan->setMoneyAccount($usd);
        $this->em->persist($plan);
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $today, $today);
        self::getContainer()->get(FxRateStore::class)->upsert('USD', ['2026-10-20' => '90', '2026-10-22' => '110']);
        $query = self::getContainer()->get(PaymentTimelineQuery::class);
        $all = $query($company, $today, $tomorrow, $today);
        self::assertSame('20900.00', $all['current']);
        self::assertSame('11000.00', $all['closing']);
        self::assertSame('9900.00', $all['outflow']);
        self::assertSame('0.00', $all['fxDifference']);
        self::assertNull($all['gap']);
        self::assertSame('-100.00', $all['currencyGaps']['USD']['worst']['amount']);
        self::assertSame('-100.00', $all['accountGaps'][$usd->getId()]['worst']['amount']);
        self::assertSame('2026-10-20', $all['rates']['USD']['date']);
        self::assertSame('20000.00', $query($company, $today, $tomorrow, $today, [], 'RUB')['closing']);
        self::assertSame('-100.00', $query($company, $today, $tomorrow, $today, [], 'USD')['closing']);
        self::assertSame('-9000.00', $query($company, $today, $tomorrow, $today, [(string) $usd->getId()])['closing']);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        $counts = [];
        foreach ([14, 56] as $days) {
            $queries->reset();
            $query($company, $today, $today->modify("+$days days"), $today);
            $counts[] = count($queries->getData()['default']);
            $this->extraAccount($company, 'KZT');
        }
        self::assertGreaterThan(0, $counts[0]);
        self::assertSame($counts[0], $counts[1]);
        $preview = self::getContainer()->get(PreviewTimelineAction::class);
        $move = ['action' => 'move', 'ids' => [$plan->getId()], 'date' => '2027-01-01'];
        self::assertSame('20900.00', $preview($company, $move, $today)['after']['amount']);
        self::assertSame('10.00', $preview($company, $move + ['viewCurrency' => 'USD'], $today)['after']['amount']);
    }

    public function testHistoricalRevaluationAndOpeningInput(): void
    {
        [$company, $usd, $extra] = $this->fixture('USD', 'USD', false);
        $from = new \DateTimeImmutable('2026-10-20');
        $to = $from->modify('+1 day');
        $usd->setOpeningBalanceDate($from)->setOpeningBalance('10.00');
        $extra->setOpeningBalanceDate($to)->setOpeningBalance('5.00');
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $from, $to);
        self::getContainer()->get(FxRateStore::class)->upsert('USD', ['2026-10-19' => '80', '2026-10-20' => '90', '2026-10-21' => '95']);
        $all = self::getContainer()->get(PaymentTimelineQuery::class)($company, $from, $to, $to->modify('+1 day'));
        self::assertSame('800.00', $all['opening']);
        self::assertSame('1425.00', $all['closing']);
        self::assertSame('475.00', $all['adjustment']);
        self::assertSame('150.00', $all['fxDifference']);
        self::assertSame('0.00', $all['inflow']);
    }

    public function testWalletAndMissingFiatRatesStayVisible(): void
    {
        [$company, $wallet, $eur] = $this->fixture('BTC', 'EUR', false, \App\Cash\Enum\Accounts\MoneyAccountType::CRYPTO_WALLET);
        $today = new \DateTimeImmutable('2026-10-21');
        $wallet->setOpeningBalanceDate($today)->setOpeningBalance('1.23');
        $eur->setOpeningBalanceDate($today)->setOpeningBalance('100.00');
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $today, $today);
        $query = self::getContainer()->get(PaymentTimelineQuery::class);
        $all = $query($company, $today, $today, $today);
        self::assertContains('BTC', $all['excluded']);
        self::assertContains('EUR', $all['excluded']);
        self::assertSame('1.23', $all['accountSeries'][$wallet->getId()]['2026-10-21']);
        self::assertSame('100.00', $query($company, $today, $today, $today, [], 'EUR')['closing']);
        self::assertSame('1.23', $query($company, $today, $today, $today, [], 'BTC')['closing']);
    }

    public function testTransferAtActualRateNetsToZero(): void
    {
        [$company, $rub, $usd] = $this->fixture('RUB', 'USD');
        $date = new \DateTimeImmutable('2026-10-21');
        self::getContainer()->get(\App\Cash\Facade\CashFacade::class)->createTransfer(new \App\Cash\Application\DTO\CreateCashTransferCommand(
            (string) $company->getId(), (string) $rub->getId(), (string) $usd->getId(), '9500.00', '100.00', $date, 'fx-timeline'
        ));
        self::getContainer()->get(FxRateStore::class)->upsert('USD', ['2026-10-20' => '90']);
        $data = self::getContainer()->get(PaymentTimelineQuery::class)($company, $date, $date, $date->modify('+1 day'));
        self::assertSame('9500.00', $data['outflow']);
        self::assertSame('9500.00', $data['inflow']);
        self::assertSame('-500.00', $data['fxDifference']);

        $usd->setOpeningBalanceDate($date->modify('+1 day'));
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $date, $date->modify('+1 day'));
        $updated = self::getContainer()->get(PaymentTimelineQuery::class)($company, $date, $date, $date->modify('+1 day'));
        self::assertSame('0.00', $updated['inflow']);
        self::assertSame('0.00', $updated['fxDifference']);
    }

    public function testPreviewIncludesAccountGapWhenOtherAccountCoversPayment(): void
    {
        [$company, $a, $b] = $this->fixture('USD', 'USD', false);
        $today = new \DateTimeImmutable('2026-10-21');
        $a->setOpeningBalanceDate($today)->setOpeningBalance('10.00');
        $b->setOpeningBalanceDate($today)->setOpeningBalance('200.00');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $this->em->persist($category);
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $today, $today);
        $input = ['action' => 'create', 'key' => Uuid::uuid7()->toString(), 'category' => $category->getId(), 'account' => $a->getId(), 'amount' => '100.00', 'date' => '2026-10-21', 'type' => 'OUTFLOW', 'viewCurrency' => 'USD'];
        $after = self::getContainer()->get(PreviewTimelineAction::class)($company, $input, $today)['after'];
        self::assertSame('110.00', $after['amount']);
        self::assertNull($after['gap']);
        self::assertSame('-90.00', $after['accountGaps'][$a->getId()]['worst']['amount']);
    }

    public function testPreviewOfMixedSeriesNeedsConfirmation(): void
    {
        [$company] = $this->fixture('USD', 'EUR', false);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Серия');
        $this->em->persist($category);
        $this->em->flush();
        $today = new \DateTimeImmutable('2026-10-21');
        $actor = (string) $company->getUser()?->getId();
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        $preview = self::getContainer()->get(PreviewTimelineAction::class);
        $key = Uuid::uuid7()->toString();
        $input = ['category' => $category->getId(), 'type' => 'OUTFLOW', 'amount' => '100.00', 'date' => '2026-10-21', 'currency' => 'USD'];
        $change($company, $actor, ['action' => 'create', 'key' => $key, 'repeat' => 'WEEKLY', 'until' => '2026-10-28'] + $input, $today);
        $series = self::getContainer()->get(PaymentPlanRepository::class)->recurringPlans((string) $company->getId());
        $change($company, $actor, ['action' => 'edit', 'ids' => [$series[1]->getId()], 'currency' => 'EUR', 'date' => '2026-10-28', 'confirmCurrency' => true] + $input, $today);
        $edit = ['action' => 'edit', 'ids' => [$key], 'viewCurrency' => 'USD', 'following' => true] + $input;
        try {
            $preview($company, $edit, $today);
            self::fail('Подтверждение обязательно');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Подтвердите', $error->getMessage());
        }
        $confirmed = ['confirmCurrency' => true] + $edit;
        self::assertSame('-200.00', $preview($company, $confirmed, $today)['after']['amount']);
        $change($company, $actor, $confirmed, $today);
        self::assertSame('USD', $series[1]->getCurrency());
    }
}
