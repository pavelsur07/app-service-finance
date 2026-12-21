<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\AddCashTransactionAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\DTO\CashTransactionSplitInput;
use App\Cash\Application\DTO\CashTransactionSplitsInput;
use App\Cash\Application\Transaction\SaveCashTransactionSplitsAction;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\PaymentPlan\PaymentPlanMatch;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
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
 * Правка операции пересопоставляет её с платёжным календарём: подходящая связь остаётся,
 * переставшая подходить снимается (план → «Запланировано»), затем ищется новый план.
 */
final class UpdateCashTransactionPlanMatchTest extends IntegrationTestCase
{
    private Company $company;
    private MoneyAccount $rubAccount;
    private MoneyAccount $usdAccount;
    private CashflowCategory $category;
    private \DateTimeImmutable $day;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail(Uuid::uuid4()->toString().'@example.test')->build();
        $this->company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->build();
        $this->rubAccount = $this->account('Альфа', 'RUB', MoneyAccountType::BANK);
        $this->usdAccount = $this->account('Ориенбонк', 'USD', MoneyAccountType::EWALLET);
        $this->category = new CashflowCategory(Uuid::uuid4()->toString(), $this->company);
        $this->category->setName('Подписки');
        $this->day = new \DateTimeImmutable('-1 day midnight');

        $project = new ProjectDirection(Uuid::uuid4()->toString(), $this->company, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter((string) $this->company->getId(), FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);

        foreach ([$user, $this->company, $this->rubAccount, $this->usdAccount, $this->category, $project, $center] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $this->company->getId(), $project, $center));
        $this->em->flush();
    }

    /**
     * Случай Владельца 21.12.2026: расход 114 USD внесён по ошибке приходом на рублёвый счёт,
     * затем исправлен — план календаря должен закрыться этой операцией.
     */
    public function testCorrectedForeignCurrencyPaymentClosesPlan(): void
    {
        $plan = $this->plan('114.00', $this->usdAccount);
        $tx = $this->add($this->dto(CashDirection::INFLOW, '114.00', $this->rubAccount));
        self::assertNull($this->matchedPlanId($tx));

        $this->update($tx, $this->dto(CashDirection::OUTFLOW, '114.00', $this->usdAccount));

        self::assertSame($plan->getId(), $this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($plan));
    }

    public function testEditThatStillFitsKeepsMatch(): void
    {
        $plan = $this->plan('500.00', $this->rubAccount);
        $tx = $this->add($this->dto(CashDirection::OUTFLOW, '500.00', $this->rubAccount));
        self::assertSame($plan->getId(), $this->matchedPlanId($tx));

        $dto = $this->dto(CashDirection::OUTFLOW, '510.00', $this->rubAccount);
        $dto->description = 'Уточнили назначение';
        $this->update($tx, $dto);

        self::assertSame($plan->getId(), $this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($plan));
    }

    /**
     * Связь, созданная по прежним правилам (до 17.12.2026 направление и счёт не сверялись),
     * правкой описания не перепроверяется: план не должен молча вернуться в «Запланировано».
     */
    public function testEditOfUnrelatedFieldsKeepsLegacyMatch(): void
    {
        $tx = $this->add($this->dto(CashDirection::OUTFLOW, '500.00', $this->rubAccount));
        $plan = $this->plan('500.00', $this->rubAccount);
        $plan->setType(PaymentPlanType::INFLOW);
        $plan->setStatus(PaymentPlanStatus::PAID);
        $this->em->persist(new PaymentPlanMatch(Uuid::uuid4()->toString(), $this->company, $plan, $tx, new \DateTimeImmutable()));
        $this->em->flush();

        $dto = $this->dto(CashDirection::OUTFLOW, '500.00', $this->rubAccount);
        $dto->description = 'Уточнили назначение';
        $this->update($tx, $dto);

        self::assertSame($plan->getId(), $this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($plan));
    }

    /**
     * Связь, снятая правкой разбивки (смена единственной статьи, решение D2), не возвращается
     * следующей правкой описания: статья влияет только на ранг кандидата, не на допуск.
     */
    public function testDescriptionEditDoesNotRestoreMatchDroppedBySplitEdit(): void
    {
        $plan = $this->plan('500.00', $this->rubAccount);
        $tx = $this->add($this->dto(CashDirection::OUTFLOW, '500.00', $this->rubAccount));
        self::assertSame($plan->getId(), $this->matchedPlanId($tx));
        $other = new CashflowCategory(Uuid::uuid4()->toString(), $this->company);
        $other->setName('Реклама');
        $this->em->persist($other);
        $this->em->flush();

        $row = new CashTransactionSplitInput();
        $row->cashflowCategoryId = $other->getId();
        $row->amount = '500.00';
        $input = new CashTransactionSplitsInput();
        $input->rows = [$row];
        self::getContainer()->get(SaveCashTransactionSplitsAction::class)($tx, $input);
        self::assertNull($this->matchedPlanId($tx));

        $dto = $this->dto(CashDirection::OUTFLOW, '500.00', $this->rubAccount);
        $dto->cashflowCategoryId = $other->getId();
        $dto->description = 'Уточнили назначение';
        $this->update($tx, $dto);

        self::assertNull($this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($plan));
    }

    public function testEditThatBreaksMatchReopensPlan(): void
    {
        $plan = $this->plan('500.00', $this->rubAccount);
        $tx = $this->add($this->dto(CashDirection::OUTFLOW, '500.00', $this->rubAccount));
        self::assertSame($plan->getId(), $this->matchedPlanId($tx));

        $this->update($tx, $this->dto(CashDirection::INFLOW, '500.00', $this->rubAccount));

        self::assertNull($this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($plan));
    }

    public function testAmountChangeMovesMatchToFittingPlan(): void
    {
        $small = $this->plan('500.00', $this->rubAccount);
        $large = $this->plan('800.00', $this->rubAccount);
        $tx = $this->add($this->dto(CashDirection::OUTFLOW, '500.00', $this->rubAccount));
        self::assertSame($small->getId(), $this->matchedPlanId($tx));

        $this->update($tx, $this->dto(CashDirection::OUTFLOW, '800.00', $this->rubAccount));

        self::assertSame($large->getId(), $this->matchedPlanId($tx));
        self::assertSame(PaymentPlanStatus::PLANNED, $this->planStatus($small));
        self::assertSame(PaymentPlanStatus::PAID, $this->planStatus($large));
    }

    public function testRepeatedEditKeepsSingleMatch(): void
    {
        $plan = $this->plan('114.00', $this->usdAccount);
        $tx = $this->add($this->dto(CashDirection::INFLOW, '114.00', $this->rubAccount));
        $fixed = $this->dto(CashDirection::OUTFLOW, '114.00', $this->usdAccount);

        $this->update($tx, $fixed);
        $this->update($tx, $fixed);

        self::assertSame($plan->getId(), $this->matchedPlanId($tx));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM payment_plan_match WHERE company_id = ?', [$this->company->getId()]));
    }

    private function account(string $name, string $currency, MoneyAccountType $type): MoneyAccount
    {
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $this->company, $type, $name, $currency);
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('-10 days midnight'));

        return $account;
    }

    private function plan(string $amount, MoneyAccount $account): PaymentPlan
    {
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $this->company, $this->category, $this->day, $amount);
        $plan->setStatus(PaymentPlanStatus::PLANNED);
        $plan->setMoneyAccount($account);
        $this->em->persist($plan);
        $this->em->flush();

        return $plan;
    }

    private function dto(CashDirection $direction, string $amount, MoneyAccount $account): CashTransactionDTO
    {
        $dto = new CashTransactionDTO();
        $dto->companyId = (string) $this->company->getId();
        $dto->moneyAccountId = (string) $account->getId();
        $dto->direction = $direction;
        $dto->amount = $amount;
        $dto->currency = $account->getCurrency();
        $dto->occurredAt = $this->day;
        $dto->cashflowCategoryId = $this->category->getId();

        return $dto;
    }

    private function add(CashTransactionDTO $dto): CashTransaction
    {
        return self::getContainer()->get(AddCashTransactionAction::class)($dto);
    }

    private function update(CashTransaction $tx, CashTransactionDTO $dto): void
    {
        self::getContainer()->get(UpdateCashTransactionAction::class)($tx, $dto);
    }

    private function matchedPlanId(CashTransaction $tx): ?string
    {
        $planId = $this->connection->fetchOne('SELECT plan_id FROM payment_plan_match WHERE transaction_id = ?', [$tx->getId()]);

        return false === $planId ? null : (string) $planId;
    }

    private function planStatus(PaymentPlan $plan): PaymentPlanStatus
    {
        return PaymentPlanStatus::from((string) $this->connection->fetchOne('SELECT status FROM payment_plan WHERE id = ?', [$plan->getId()]));
    }
}
