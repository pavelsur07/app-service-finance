<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application;

use App\Cash\Application\PaymentPlan\MaterializeRecurringPaymentPlansAction;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Application\Service\PaymentPlan\PaymentRecurrenceService;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\PaymentPlan\PaymentRecurrenceRule;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus as PaymentPlanStatusEnum;
use App\Cash\Enum\PaymentPlan\PaymentPlanType as PaymentPlanTypeEnum;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Cash\Repository\PaymentPlan\PaymentRecurrenceRuleRepository;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Entity\User;
use App\Company\Enum\CounterpartyType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class MaterializeRecurringPaymentPlansActionTest extends TestCase
{
    public function testMaterializeCreatesMissingPlans(): void
    {
        $company = $this->createCompany();
        $category = $this->createCategory($company, 'Повторяющийся платёж');
        $rule = new PaymentRecurrenceRule(Uuid::uuid4()->toString(), $company, PaymentRecurrenceRule::FREQUENCY_MONTHLY);

        $plan = new PaymentPlan(
            Uuid::uuid4()->toString(),
            $company,
            $category,
            new \DateTimeImmutable('2024-01-01'),
            '100.00'
        );
        $plan->setRecurrenceRule($rule);
        $plan->setComment('Шаблон');
        $plan->setStatus(PaymentPlanStatusEnum::PLANNED);

        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Счёт', 'RUB');
        $counterparty = new Counterparty(Uuid::uuid4()->toString(), $company, (new CounterpartyNameNormalizer())->normalize('Контрагент'), CounterpartyType::LEGAL_ENTITY);
        $plan->setMoneyAccount($account);
        $plan->setCounterparty($counterparty);

        $ruleRepository = $this->createMock(PaymentRecurrenceRuleRepository::class);
        $ruleRepository->expects($this->once())
            ->method('findActiveByCompany')
            ->with($company)
            ->willReturn([$rule]);

        $planRepository = $this->createMock(PaymentPlanRepository::class);
        $moved = new PaymentPlan(Uuid::uuid4()->toString(), $company, $category, new \DateTimeImmutable('2024-03-01'), '200.00');
        $moved->setRecurrenceRule($rule)->setPlannedAt(new \DateTimeImmutable('2024-03-10'));
        $planRepository->expects($this->once())->method('recurringPlans')->with($company->getId())->willReturn([$plan, $moved]);

        $recurrenceService = new PaymentRecurrenceService();
        $planService = new PaymentPlanService();

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())
            ->method('persist')
            ->with($this->callback(static function (PaymentPlan $created) use ($company, $category, $rule, $account, $counterparty) {
                self::assertSame($company, $created->getCompany());
                self::assertSame($category, $created->getCashflowCategory());
                self::assertSame('2024-02-01', $created->getPlannedAt()->format('Y-m-d'));
                self::assertSame('100.00', $created->getAmount());
                self::assertSame($account, $created->getMoneyAccount());
                self::assertSame($counterparty, $created->getCounterparty());
                self::assertSame('Шаблон', $created->getComment());
                self::assertSame($rule, $created->getRecurrenceRule());
                self::assertSame(PaymentPlanStatusEnum::PLANNED, $created->getStatus());
                self::assertSame(PaymentPlanTypeEnum::OUTFLOW, $created->getType());

                return true;
            }));
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());

        $materializer = new MaterializeRecurringPaymentPlansAction(
            $ruleRepository,
            $planRepository,
            $recurrenceService,
            $planService,
            $entityManager
        );

        $createdCount = $materializer(
            $company,
            new \DateTimeImmutable('2024-02-01'),
            new \DateTimeImmutable('2024-03-01')
        );

        self::assertSame(1, $createdCount);
    }

    public function testMaterializeSkipsWhenRangeInvalid(): void
    {
        $company = $this->createCompany();

        $ruleRepository = $this->createMock(PaymentRecurrenceRuleRepository::class);
        $ruleRepository->expects($this->never())->method('findActiveByCompany');

        $planRepository = $this->createMock(PaymentPlanRepository::class);
        $planRepository->expects($this->never())->method('recurringPlans');

        $recurrenceService = new PaymentRecurrenceService();
        $planService = new PaymentPlanService();
        $entityManager = $this->createMock(EntityManagerInterface::class);

        $materializer = new MaterializeRecurringPaymentPlansAction(
            $ruleRepository,
            $planRepository,
            $recurrenceService,
            $planService,
            $entityManager
        );

        $created = $materializer(
            $company,
            new \DateTimeImmutable('2024-05-01'),
            new \DateTimeImmutable('2024-04-01')
        );

        self::assertSame(0, $created);
    }

    private function createCategory(Company $company, string $name): CashflowCategory
    {
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
        $category->setName($name);

        return $category;
    }

    private function createCompany(): Company
    {
        $user = new User(Uuid::uuid4()->toString());
        $user->setEmail('user@example.com');

        return new Company(Uuid::uuid4()->toString(), $user);
    }
}
