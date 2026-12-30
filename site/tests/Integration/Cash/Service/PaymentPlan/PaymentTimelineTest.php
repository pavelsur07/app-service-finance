<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\PaymentPlan\ChangeTimelineAction;
use App\Cash\Application\PaymentPlan\PreviewTimelineAction;
use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Infrastructure\Query\PaymentTimelineQuery;
use App\Tests\Integration\Cash\Application\CashTransferFixtures;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PaymentTimelineTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    public function testDeletedOperationDoesNotReleaseMatch(): void
    {
        [$company, $account] = $this->fixture('RUB', 'RUB', false);
        $today = new \DateTimeImmutable('2026-10-21');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today, '10.00');
        $plan->setStatus(PaymentPlanStatus::PAID);
        $transaction = new \App\Cash\Entity\Transaction\CashTransaction(Uuid::uuid7()->toString(), $company, $account, \App\Cash\Enum\Transaction\CashDirection::OUTFLOW, '10.00', 'RUB', $today->modify('-1 day'));
        $match = new \App\Cash\Entity\PaymentPlan\PaymentPlanMatch(Uuid::uuid7()->toString(), $company, $plan, $transaction, $today);
        foreach ([$category, $plan, $transaction, $match] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $query = self::getContainer()->get(PaymentTimelineQuery::class);
        self::assertSame('2026-10-20', $query($company, $today->modify('-1 day'), $today, $today)['plans'][0]['day']);
        $transaction->markDeleted(null);
        $this->em->flush();
        $item = $query($company, $today->modify('-1 day'), $today, $today)['plans'][0];
        self::assertSame('2026-10-21', $item['day']);
        self::assertTrue($item['matched']);
        self::assertTrue($item['deletedOperation']);
        $this->expectException(\DomainException::class);
        self::getContainer()->get(ChangeTimelineAction::class)($company, (string) $company->getUser()?->getId(), ['action' => 'return', 'ids' => [$plan->getId()]], $today);
    }

    public function testLegacyMonthlySeedKeepsDocumentDayAfterMoveAndFebruary(): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $date = new \DateTimeImmutable('2026-01-31');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Серия');
        $rule = new \App\Cash\Entity\PaymentPlan\PaymentRecurrenceRule(Uuid::uuid7()->toString(), $company, 'MONTHLY');
        $seed = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $date, '10.00');
        $seed->setRecurrenceRule($rule)->setPlannedAt($date->modify('+1 day'));
        foreach ([$category, $rule, $seed] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $db = $this->em->getConnection();
        $db->executeStatement('UPDATE payment_plan SET original_date=NULL WHERE id=?', [$seed->getId()]);
        $this->em->refresh($seed);
        $expand = self::getContainer()->get(\App\Cash\Application\PaymentPlan\MaterializeRecurringPaymentPlansAction::class);
        foreach (['2026-02-28', '2026-03-31'] as $day) {
            $end = new \DateTimeImmutable($day);
            self::assertSame(1, $expand($company, $end->modify('first day of this month'), $end));
            self::assertSame($day, $db->fetchOne('SELECT MAX(original_date) FROM payment_plan WHERE recurrence_rule_id=?', [$rule->getId()]));
        }
    }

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
        $paid = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today, '100.00');
        $paid->setStatus(PaymentPlanStatus::PAID);
        $this->em->persist($paid);
        $this->em->flush();
        $query = self::getContainer()->get(PaymentTimelineQuery::class);
        $result = $query($company, $today, $today, $today);
        self::assertSame('424910.80', $result['series']['2026-10-21']);
        self::assertSame('219870.50', $result['flows']['2026-10-21']['OUTFLOW']);
        self::assertSame('644781.30', $result['current']);
        self::assertSame('2026-10-29', $result['gap']['start']);
        self::assertSame('2026-11-03', $result['gap']['end']);
        self::assertSame(['date' => '2026-10-30', 'amount' => '-364889.20'], $result['gap']['worst']);
        self::assertSame($result['closing'], bcsub(bcadd($result['opening'], $result['inflow'], 2), $result['outflow'], 2));
        self::assertNull($query($company, $today, $today, $today, [(string) $b->getId()])['gap']);
        $preview = self::getContainer()->get(PreviewTimelineAction::class);
        foreach ([[[11], '2026-11-03', '-216389.20'], [[3, 4, 5, 7, 9, 11], '2026-11-03', '-26589.20'], [[1], '2026-10-21', '-124889.20']] as [$indices, $date, $minimum]) {
            $input = ['action' => 'move', 'date' => $date, 'ids' => array_map(static fn (int $n) => $plans[$n]->getId(), $indices)];
            $effect = $preview($company, $input, $today);
            self::assertSame('-364889.20', $effect['before']['amount']);
            self::assertSame($minimum, $effect['after']['amount']);
        }
        self::assertSame('2026-10-29', $plans[11]->getPlannedAt()?->format('Y-m-d'));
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

    public function testChangesAndUndo(): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $today = new \DateTimeImmutable('2026-10-21');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Расходы');
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today, '100.00');
        $this->em->persist($category);
        $this->em->persist($plan);
        $this->em->flush();
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        $actor = (string) $company->getUser()?->getId();
        $ids = ['ids' => [$plan->getId()]];
        foreach (['move', 'approve', 'pay', 'cancel'] as $action) {
            $res = $change($company, $actor, $ids + ['action' => $action, 'date' => $today->modify('+3 days')->format('Y-m-d')], $today);
            self::assertSame(match ($action) {
                'move' => 'DRAFT', 'approve' => 'APPROVED', 'pay' => 'PAID', default => 'CANCELED',
            }, $plan->getStatus()->value);
            $change($company, $actor, ['action' => 'undo', 'token' => $res['undo']], $today);
            self::assertSame('DRAFT', $plan->getStatus()->value);
            self::assertEquals($today, $plan->getPlannedAt());
        }
        $input = ['action' => 'create', 'key' => Uuid::uuid7()->toString(), 'category' => $category->getId(), 'amount' => '20.00',
            'type' => 'OUTFLOW', 'date' => '2027-01-31', 'repeat' => 'MONTHLY', 'until' => '2027-03-31'];
        $change($company, $actor, $input, $today);
        $change($company, $actor, $input, $today);
        self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], $this->connection->fetchFirstColumn('SELECT expected_at FROM payment_plan WHERE recurrence_rule_id IS NOT NULL AND company_id = ? ORDER BY expected_at', [$company->getId()]));
        $query = self::getContainer()->get(PaymentTimelineQuery::class);
        $data = $query($company, $today, new \DateTimeImmutable('2027-03-31'), $today);
        self::assertEmpty($data['plans'][0]['moves'] ?? []);
        $edit = ['action' => 'edit', 'ids' => [$input['key']], 'following' => true, 'amount' => '35.00'] + $input;
        $change($company, $actor, $edit, $today);
        self::getContainer()->get(\App\Cash\Application\PaymentPlan\MaterializeRecurringPaymentPlansAction::class)($company, $today, new \DateTimeImmutable('2027-03-31'));
        self::assertSame(['35.00', '35.00', '35.00'], $this->connection->fetchFirstColumn('SELECT amount FROM payment_plan WHERE recurrence_rule_id IS NOT NULL AND company_id = ? ORDER BY expected_at', [$company->getId()]));
        $res = $change($company, $actor, $ids + ['action' => 'pay'], $today);
        $plan->setComment('Изменение');
        $this->em->flush();
        $this->expectException(\DomainException::class);
        $change($company, $actor, ['action' => 'undo', 'token' => $res['undo']], $today);
    }

    public function testCanceledPlansAndTransfersAreListedOutsideForecast(): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $today = new \DateTimeImmutable('2026-10-21');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Прочее');
        $this->em->persist($category);
        $plan = function (string $date, string $amount) use ($company, $category): PaymentPlan {
            $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, new \DateTimeImmutable($date), $amount);
            $this->em->persist($plan);

            return $plan;
        };
        $transfer = $plan('2026-10-22', '100.00')->setType(PaymentPlanType::TRANSFER)->setStatus(PaymentPlanStatus::PLANNED);
        $canceled = $plan('2026-10-23', '50.00')->setStatus(PaymentPlanStatus::CANCELED);
        $plan('2027-01-23', '1.00')->setStatus(PaymentPlanStatus::CANCELED);
        $this->em->flush();
        $query = self::getContainer()->get(PaymentTimelineQuery::class);
        $companyId = (string) $company->getId();
        $to = $today->modify('+13 days');
        $outside = static fn (string ...$accounts): array => array_column($query->outside($companyId, $today, $to, array_values($accounts)), 'status', 'id');
        self::assertSame([$transfer->getId() => 'PLANNED', $canceled->getId() => 'CANCELED'], $outside());
        self::assertSame([], $outside(Uuid::uuid7()->toString()));
        self::assertSame([], $query->outside($companyId, $today, $to, [], 'USD'));
        self::assertCount(2, $query->outside($companyId, $today, $to, [], 'RUB'));
        self::assertSame([], $query->outside(Uuid::uuid7()->toString(), $today, $to, []));
        $before = $query($company, $today, $to, $today);
        self::assertSame([], array_intersect([$transfer->getId(), $canceled->getId()], array_column($before['plans'], 'id')));

        // План-перевод можно только отменить и вернуть отмену.
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        $actor = (string) $company->getUser()?->getId();
        $ids = ['ids' => [$transfer->getId()], 'versions' => [$transfer->getId() => $transfer->getVersion()]];
        $token = $change($company, $actor, $ids + ['action' => 'cancel'], $today)['undo'];
        self::assertSame('CANCELED', $outside()[$transfer->getId()]);
        self::assertSame($before['closing'], $query($company, $today, $to, $today)['closing']);
        $change($company, $actor, ['action' => 'undo', 'token' => $token], $today);
        self::assertSame(['PLANNED', 'TRANSFER'], [$transfer->getStatus()->value, $transfer->getType()->value]);
        $this->expectException(NotFoundHttpException::class);
        $change($company, $actor, ['ids' => $ids['ids'], 'action' => 'pay'], $today);
    }

    public function testPreviewFollowingWhenFirstOccurrenceMovedOutsideHorizon(): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $this->em->persist($category);
        $this->em->flush();
        $today = new \DateTimeImmutable('2026-10-21');
        $actor = (string) $company->getUser()?->getId();
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        $key = Uuid::uuid7()->toString();
        $input = ['category' => $category->getId(), 'type' => 'OUTFLOW', 'amount' => '100.00', 'date' => '2026-10-21'];
        $change($company, $actor, ['action' => 'create', 'key' => $key, 'repeat' => 'WEEKLY', 'until' => '2026-10-28'] + $input, $today);
        $change($company, $actor, ['action' => 'move', 'ids' => [$key], 'date' => '2026-12-30'], $today);
        $edit = ['action' => 'edit', 'ids' => [$key], 'date' => '2026-12-30', 'amount' => '50.00', 'following' => true] + $input;
        $effect = self::getContainer()->get(PreviewTimelineAction::class)($company, $edit, $today);
        self::assertSame('-100.00', $effect['before']['amount']);
        self::assertSame('-50.00', $effect['after']['amount']);
    }

    public function testEditKeepsHiddenFreezeOnInflow(): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Выручка');
        $category->setOperationType(PaymentPlanType::INFLOW);
        $today = new \DateTimeImmutable('today');
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today, '20.00');
        $plan->setType(PaymentPlanType::INFLOW)->setIsFrozen(true)->setProbability(70);
        $this->em->persist($category);
        $this->em->persist($plan);
        $this->em->flush();
        self::getContainer()->get(ChangeTimelineAction::class)($company, (string) $company->getUser()?->getId(), [
            'action' => 'edit', 'ids' => [$plan->getId()], 'type' => 'INFLOW', 'category' => $category->getId(),
            'date' => $today->format('Y-m-d'), 'amount' => '40.00',
        ], $today);
        self::assertTrue($plan->isFrozen());
        self::assertSame('40.00', $plan->getAmount());
        self::assertSame(70, $plan->getProbability());
        self::assertSame('DRAFT', $plan->getStatus()->value);

        // Пока фиксация не снята, срок не переносится.
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        $actor = (string) $company->getUser()?->getId();
        $move = ['action' => 'move', 'ids' => [$plan->getId()], 'date' => $today->modify('+3 days')->format('Y-m-d')];
        try {
            $change($company, $actor, $move, $today);
            self::fail('Зафиксированный срок не переносится.');
        } catch (\DomainException) {
            self::assertEquals($today, $plan->getPlannedAt());
        }
    }

    public function testInflowCanBeUnfrozenAndMoved(): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Выручка');
        $category->setOperationType(PaymentPlanType::INFLOW);
        $today = new \DateTimeImmutable('today');
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today, '20.00');
        $plan->setType(PaymentPlanType::INFLOW)->setIsFrozen(true);
        $this->em->persist($category);
        $this->em->persist($plan);
        $this->em->flush();
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        $actor = (string) $company->getUser()?->getId();
        $change($company, $actor, [
            'action' => 'edit', 'ids' => [$plan->getId()], 'type' => 'INFLOW', 'category' => $category->getId(),
            'date' => $today->format('Y-m-d'), 'amount' => '20.00', 'frozen' => false,
        ], $today);
        $moved = $today->modify('+3 days')->format('Y-m-d');
        $change($company, $actor, ['action' => 'move', 'ids' => [$plan->getId()], 'date' => $moved], $today);
        self::assertSame([false, $moved], [$plan->isFrozen(), $plan->getPlannedAt()?->format('Y-m-d')]);
    }

    /** @return iterable<string, array{PaymentPlanStatus, string}> */
    public static function closedPlans(): iterable
    {
        foreach ([PaymentPlanStatus::PAID, PaymentPlanStatus::CANCELED] as $status) {
            foreach (['edit', 'approve', 'move', 'cancel', 'pay'] as $action) {
                yield $status->value.' '.$action => [$status, $action];
            }
        }
    }

    #[DataProvider('closedPlans')]
    public function testClosedPlanRejectsChanges(PaymentPlanStatus $status, string $action): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $today = new \DateTimeImmutable('today');
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today, '20.00');
        $plan->setStatus($status);
        $this->em->persist($category);
        $this->em->persist($plan);
        $this->em->flush();
        try {
            self::getContainer()->get(ChangeTimelineAction::class)($company, (string) $company->getUser()?->getId(), [
                'action' => $action, 'ids' => [$plan->getId()], 'type' => 'OUTFLOW', 'category' => $category->getId(),
                'date' => $today->modify('+1 day')->format('Y-m-d'), 'amount' => '40.00',
            ], $today);
            self::fail('Закрытый план не меняется.');
        } catch (\DomainException $error) {
            self::assertSame('Операция уже оплачена или отменена.', $error->getMessage());
        }
        self::assertSame(
            ['status' => $status->value, 'amount' => '20.00', 'expected_at' => $today->format('Y-m-d')],
            $this->connection->fetchAssociative('SELECT status, amount, expected_at FROM payment_plan WHERE id = ?', [$plan->getId()]),
        );
    }

    public function testConcurrentPaymentCannotOverwriteMove(): void
    {
        [$company] = $this->fixture('RUB', 'RUB', false);
        $today = new \DateTimeImmutable('today');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Оплата');
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $today, '100.00');
        $this->em->persist($category);
        $this->em->persist($plan);
        $this->em->flush();
        $writer = \Doctrine\DBAL\DriverManager::getConnection($this->connection->getParams());
        $writer->executeStatement("SET lock_timeout = '250ms'");
        $this->connection->beginTransaction();
        $date = $today->modify('+3 days')->format('Y-m-d');
        $actor = (string) $company->getUser()?->getId();
        $change = self::getContainer()->get(ChangeTimelineAction::class);
        try {
            $change($company, $actor, ['action' => 'move', 'date' => $date, 'ids' => [$plan->getId()]], $today);
            try {
                $writer->executeStatement("UPDATE payment_plan SET status = 'PAID' WHERE id = ? AND company_id = ?", [$plan->getId(), $company->getId()]);
                self::fail('Конкурентная запись прошла до фиксации переноса.');
            } catch (\Doctrine\DBAL\Exception\DriverException $error) {
                self::assertSame('55P03', $error->getSQLState());
            }
            $this->connection->commit();
        } finally {
            $writer->close();
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }
        $change($company, $actor, ['action' => 'pay', 'ids' => [$plan->getId()]], $today);
        self::assertSame($date, $plan->getPlannedAt()?->format('Y-m-d'));
        self::assertSame('PAID', $plan->getStatus()->value);
    }

    public function testAccountOpeningIsNotIncome(): void
    {
        [$company, $account] = $this->fixture('RUB', 'RUB', false);
        $start = new \DateTimeImmutable('2026-10-19');
        $end = $start->modify('+1 day');
        $account->setOpeningBalanceDate($end)->setOpeningBalance('100.00');
        $this->em->persist(new \App\Cash\Entity\Transaction\CashTransaction(Uuid::uuid7()->toString(), $company, $account, \App\Cash\Enum\Transaction\CashDirection::OUTFLOW, '10.00', 'RUB', $end));
        $this->em->flush();
        self::getContainer()->get(DailyBalanceRecalculator::class)->recalcRange($company, $start, $end);
        $data = self::getContainer()->get(PaymentTimelineQuery::class)($company, $start, $end, $end->modify('+1 day'));
        self::assertSame('0.00', $data['opening']);
        self::assertSame('0.00', $data['inflow']);
        self::assertSame('100.00', $data['adjustment']);
        self::assertSame('90.00', $data['closing']);
        self::assertSame('10.00', $data['flows']['2026-10-20']['OUTFLOW']);
    }

    public function testDragBeyondTwoMonthsChecksLocalDeficitWithoutWriting(): void
    {
        [$company, $account] = $this->fixture('USD', 'RUB', false);
        $today = new \DateTimeImmutable('2026-10-21');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Расходы');
        $this->em->persist($category);
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, new \DateTimeImmutable('2027-01-08'), '120.00');
        $plan->setMoneyAccount($account);
        $this->em->persist($plan);
        $this->em->flush();
        self::getContainer()->get(\App\Cash\Infrastructure\Query\FxRateStore::class)->upsert('USD', ['2026-10-21' => '90']);
        $preview = self::getContainer()->get(PreviewTimelineAction::class);
        $id = $plan->getId();
        $input = ['action' => 'move', 'drag' => true, 'date' => '2027-01-05', 'original' => '2027-01-08', 'ids' => [$id], 'versions' => [$id => $plan->getVersion()]];
        $effect = $preview($company, $input, $today);
        self::assertSame('2027-01-05', $effect['day']);
        self::assertSame(['-10800.00', '-120.00', '-120.00'], array_column($effect['balances'], 'after'));
        self::assertSame('2027-01-05', $effect['balances'][2]['warning']['date']);
        self::assertSame('2027-01-08', $plan->getPlannedAt()?->format('Y-m-d'));
        $input['date'] = '2027-01-11';
        self::assertSame([], array_filter(array_column($preview($company, $input, $today)['balances'], 'warning')));
        ++$input['versions'][$id];
        $this->expectException(\DomainException::class);
        $preview($company, $input, $today);
    }
}
