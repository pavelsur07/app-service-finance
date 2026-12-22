<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\AddCashTransactionAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Transaction\BulkDeleteCashTransactionsAction;
use App\Cash\Application\Transaction\DeleteCashTransactionAction;
use App\Cash\Application\Transaction\RestoreCashTransactionAction;
use App\Cash\Application\Transaction\RestoreCashTransactionsAction;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\PaymentPlan\PaymentPlanMatch;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

/**
 * Удаление операции снимает её связь с платёжным календарём: оплата держалась на удалённом
 * факте, план возвращается в «Запланировано». Восстановление сопоставляет операцию заново,
 * как при создании.
 */
final class DeleteCashTransactionPlanMatchTest extends IntegrationTestCase
{
    private Company $company;
    private MoneyAccount $account;
    private CashflowCategory $category;
    private \DateTimeImmutable $day;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail(Uuid::uuid4()->toString().'@example.test')->build();
        $this->company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->build();
        $this->account = new MoneyAccount(Uuid::uuid4()->toString(), $this->company, MoneyAccountType::BANK, 'Альфа', 'RUB');
        $this->account->setOpeningBalance('0');
        $this->account->setOpeningBalanceDate(new \DateTimeImmutable('-10 days midnight'));
        $this->category = new CashflowCategory(Uuid::uuid4()->toString(), $this->company);
        $this->category->setName('Аренда');
        $this->day = new \DateTimeImmutable('-1 day midnight');

        $project = new ProjectDirection(Uuid::uuid4()->toString(), $this->company, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter((string) $this->company->getId(), FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);

        foreach ([$user, $this->company, $this->account, $this->category, $project, $center] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $this->company->getId(), $project, $center));
        $this->em->flush();
    }

    public function testDeleteReleasesMatchAndReopensPlan(): void
    {
        $plan = $this->plan('500.00');
        $tx = $this->add('500.00');
        self::assertSame($plan->getId(), $this->matchedPlanId($tx));

        self::getContainer()->get(DeleteCashTransactionAction::class)($tx, null, 'Дубль');

        self::assertNull($this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($plan));
        $diff = $this->connection->fetchOne(
            "SELECT diff FROM audit_log WHERE entity_id = ? AND diff::text LIKE '%paymentPlanMatch%'",
            [$tx->getId()],
        );
        self::assertIsString($diff);
        self::assertSame([
            'paymentPlanMatch' => ['before' => $plan->getId(), 'after' => null],
            'paymentPlanStatus' => ['PAID', 'PLANNED'],
        ], json_decode($diff, true, 512, \JSON_THROW_ON_ERROR));
    }

    /** Случай Владельца: ошибочную операцию удалили и внесли заново — план закрывает новая. */
    public function testReenteredPaymentClosesPlanFreedByDeletion(): void
    {
        $plan = $this->plan('500.00');
        $wrong = $this->add('500.00');
        self::getContainer()->get(DeleteCashTransactionAction::class)($wrong);

        $fixed = $this->add('500.00');

        self::assertSame($plan->getId(), $this->matchedPlanId($fixed));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($plan));
    }

    public function testBulkDeleteReleasesEveryMatch(): void
    {
        $first = $this->plan('500.00');
        $second = $this->plan('800.00');
        $unmatched = $this->add('3000.00');
        $a = $this->add('500.00');
        $b = $this->add('800.00');
        self::assertSame($first->getId(), $this->matchedPlanId($a));
        self::assertSame($second->getId(), $this->matchedPlanId($b));

        $deleted = self::getContainer()->get(BulkDeleteCashTransactionsAction::class)(
            $this->company,
            [$a->getId(), $b->getId(), $unmatched->getId()],
            null,
        );

        self::assertSame(3, $deleted);
        self::assertSame(0, $this->matchCount());
        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($first));
        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($second));
    }

    public function testRestoreMatchesPlanAgain(): void
    {
        $plan = $this->plan('500.00');
        $tx = $this->add('500.00');
        self::getContainer()->get(DeleteCashTransactionAction::class)($tx);
        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($plan));

        self::getContainer()->get(RestoreCashTransactionAction::class)($tx);

        self::assertSame($plan->getId(), $this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($plan));
    }

    public function testBulkRestoreMatchesPlansAgain(): void
    {
        $first = $this->plan('500.00');
        $second = $this->plan('800.00');
        $a = $this->add('500.00');
        $b = $this->add('800.00');
        self::getContainer()->get(BulkDeleteCashTransactionsAction::class)($this->company, [$a->getId(), $b->getId()], null);
        self::assertSame(0, $this->matchCount());

        self::getContainer()->get(RestoreCashTransactionsAction::class)($this->company, [(string) $a->getId(), (string) $b->getId()]);

        self::assertSame($first->getId(), $this->matchedPlanId($a));
        self::assertSame($second->getId(), $this->matchedPlanId($b));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($first));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($second));
    }

    /**
     * Две восстановленные операции подходят к одному плану: план достаётся одной, пакет не
     * падает на уникальности связи (сопоставление читает занятость плана из БД).
     */
    public function testBulkRestoreOfTwoFittingPaymentsMatchesPlanOnce(): void
    {
        $plan = $this->plan('500.00');
        $a = $this->add('500.00');
        $b = $this->add('500.00');
        self::getContainer()->get(BulkDeleteCashTransactionsAction::class)($this->company, [$a->getId(), $b->getId()], null);

        $restored = self::getContainer()->get(RestoreCashTransactionsAction::class)($this->company, [(string) $a->getId(), (string) $b->getId()]);

        self::assertSame(2, $restored);
        self::assertSame(1, $this->matchCount());
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($plan));
    }

    /** План, который за время удаления закрыла другая операция, восстановленная не забирает. */
    public function testRestoreLeavesPlanClosedByAnotherPayment(): void
    {
        $plan = $this->plan('500.00');
        $wrong = $this->add('500.00');
        self::getContainer()->get(DeleteCashTransactionAction::class)($wrong);
        $fixed = $this->add('500.00');

        self::getContainer()->get(RestoreCashTransactionAction::class)($wrong);

        self::assertNull($this->matchedPlanId($wrong));
        self::assertSame($plan->getId(), $this->matchedPlanId($fixed));
    }

    /** Давняя связь с планом не в статусе «Оплачено» снимается, статус плана не меняется. */
    public function testDeleteReleasesLegacyMatchOfUnpaidPlanWithoutStatusChange(): void
    {
        $plan = $this->plan('500.00');
        $tx = $this->add('3000.00');
        $plan->setStatus(PaymentPlanStatus::APPROVED);
        $this->em->persist(new PaymentPlanMatch(Uuid::uuid4()->toString(), $this->company, $plan, $tx, new \DateTimeImmutable()));
        $this->em->flush();

        self::getContainer()->get(DeleteCashTransactionAction::class)($tx);

        self::assertNull($this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::APPROVED, $this->planStatus($plan));
        $diff = $this->connection->fetchOne(
            "SELECT diff FROM audit_log WHERE entity_id = ? AND diff::text LIKE '%paymentPlanMatch%'",
            [$tx->getId()],
        );
        self::assertIsString($diff);
        self::assertSame(
            ['paymentPlanMatch' => ['before' => $plan->getId(), 'after' => null]],
            json_decode($diff, true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Связь, оставшаяся у операции, удалённой до этого исправления (на проде — одна такая),
     * восстановлением не дублируется: операция возвращается со своим планом.
     */
    public function testRestoreKeepsMatchLeftOnDeletedTransaction(): void
    {
        $plan = $this->plan('500.00');
        $tx = $this->add('500.00');
        $tx->markDeleted(null);
        $this->em->flush();

        self::getContainer()->get(RestoreCashTransactionAction::class)($tx);

        self::assertSame($plan->getId(), $this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($plan));
        self::assertSame(1, $this->matchCount());
    }

    public function testDeleteWithoutMatchLeavesPlansUntouched(): void
    {
        $plan = $this->plan('500.00');
        $tx = $this->add('3000.00');
        self::assertNull($this->matchedPlanId($tx));

        self::getContainer()->get(DeleteCashTransactionAction::class)($tx);

        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($plan));
        self::assertSame(0, $this->matchCount());
    }

    private function plan(string $amount): PaymentPlan
    {
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $this->company, $this->category, $this->day, $amount);
        $plan->setStatus(PaymentPlanStatus::PLANNED);
        $plan->setMoneyAccount($this->account);
        $this->em->persist($plan);
        $this->em->flush();

        return $plan;
    }

    private function add(string $amount): CashTransaction
    {
        $dto = new CashTransactionDTO();
        $dto->companyId = (string) $this->company->getId();
        $dto->moneyAccountId = (string) $this->account->getId();
        $dto->direction = CashDirection::OUTFLOW;
        $dto->amount = $amount;
        $dto->currency = 'RUB';
        $dto->occurredAt = $this->day;
        $dto->cashflowCategoryId = $this->category->getId();

        return self::getContainer()->get(AddCashTransactionAction::class)($dto);
    }

    private function matchedPlanId(CashTransaction $tx): ?string
    {
        $planId = $this->connection->fetchOne('SELECT plan_id FROM payment_plan_match WHERE transaction_id = ?', [$tx->getId()]);

        return false === $planId ? null : (string) $planId;
    }

    private function matchCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM payment_plan_match WHERE company_id = ?', [$this->company->getId()]);
    }

    private function planStatus(PaymentPlan $plan): PaymentPlanStatus
    {
        return PaymentPlanStatus::from((string) $this->connection->fetchOne('SELECT status FROM payment_plan WHERE id = ?', [$plan->getId()]));
    }
}
