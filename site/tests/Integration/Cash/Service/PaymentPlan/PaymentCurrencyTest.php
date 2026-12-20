<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\PaymentPlan\ChangeTimelineAction;
use App\Cash\Entity\Transaction\CashflowCategory;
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
        self::assertSame([], $repo->sumRubForecastByDay($company, $today, $today->modify('+10 days')));
        $edit = ['action' => 'edit', 'ids' => [$key], 'account' => $rub->getId(), 'currency' => 'RUB'] + $input;
        $result = $change($company, $actor, ['confirmCurrency' => true] + $edit, $today);
        $change($company, $actor, ['action' => 'undo', 'token' => $result['undo']], $today);
        foreach ($repo->recurringPlans((string) $company->getId()) as $plan) {
            self::assertSame('USD', $plan->getCurrency());
        }
        $this->expectException(\DomainException::class);
        $change($company, $actor, $edit, $today);
    }
}
