<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application;

use App\Cash\Application\DTO\PaymentPlanDTO;
use App\Cash\Application\PaymentPlan\CreatePaymentPlanAction;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanDtoApplier;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus as PaymentPlanStatusEnum;
use App\Cash\Enum\PaymentPlan\PaymentPlanType as PaymentPlanTypeEnum;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/**
 * Action'ы платёжного календаря (этап 5.2 плана Cash; было PaymentCalendarFacade).
 */
final class PaymentPlanActionsTest extends TestCase
{
    public function testCreatePlanFromDtoMapsProbabilityAndFrozenWithExpectedAtFallback(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $paymentPlanService = new PaymentPlanService();

        $company = $this->createCompany();
        $category = $this->createCategory($company, 'Расходы');

        $dto = new PaymentPlanDTO();
        $dto->plannedAt = new \DateTimeImmutable('2024-05-11');
        $dto->expectedAt = null;
        $dto->amount = '1250.00';
        $dto->cashflowCategory = $category;
        $dto->probability = 50;
        $dto->isFrozen = true;
        $dto->status = PaymentPlanStatusEnum::APPROVED->value;

        $entityManager
            ->expects(self::once())
            ->method('persist');
        $entityManager
            ->expects(self::once())
            ->method('flush');

        $plan = (new CreatePaymentPlanAction($entityManager, new PaymentPlanDtoApplier($paymentPlanService), $this->createMock(PaymentPlanRepository::class), $this->createMock(ManagerRegistry::class)))($company, $dto);

        self::assertSame(50, $plan->getProbability());
        self::assertTrue($plan->isFrozen());
        self::assertSame('2024-05-11', $plan->getExpectedAt()?->format('Y-m-d'));
        self::assertSame(PaymentPlanStatusEnum::APPROVED, $plan->getStatus());
        self::assertSame(PaymentPlanTypeEnum::OUTFLOW, $plan->getType());
    }

    public function testCreateRejectsNegativePlanBeforeWriting(): void
    {
        $company = $this->createCompany();
        $dto = new PaymentPlanDTO();
        $dto->cashflowCategory = $this->createCategory($company, 'Расходы');
        $dto->amount = '-500.00';
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\DomainException::class);
        (new CreatePaymentPlanAction($entityManager, new PaymentPlanDtoApplier(new PaymentPlanService()), $this->createMock(PaymentPlanRepository::class), $this->createMock(ManagerRegistry::class)))($company, $dto);
    }

    public function testCreateRejectsUnknownStatusWithoutWriting(): void
    {
        $company = $this->createCompany();
        $dto = new PaymentPlanDTO();
        $dto->plannedAt = new \DateTimeImmutable('2024-05-11');
        $dto->expectedAt = null;
        $dto->amount = '100.00';
        $dto->cashflowCategory = $this->createCategory($company, 'Расходы');
        $dto->status = 'unknown';
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\ValueError::class);

        (new CreatePaymentPlanAction($entityManager, new PaymentPlanDtoApplier(new PaymentPlanService()), $this->createMock(PaymentPlanRepository::class), $this->createMock(ManagerRegistry::class)))($company, $dto);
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
