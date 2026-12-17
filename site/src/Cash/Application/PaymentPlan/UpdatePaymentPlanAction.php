<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\DTO\PaymentPlanDTO;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanDtoApplier;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Company\Entity\Company;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Сохраняет изменения планового платежа из формы платёжного календаря.
 */
final class UpdatePaymentPlanAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PaymentPlanDtoApplier $dtoApplier,
    ) {
    }

    public function __invoke(PaymentPlan $plan, Company $company, PaymentPlanDTO $dto): void
    {
        $this->entityManager->wrapInTransaction(function () use ($plan, $company, $dto): void {
            $this->entityManager->refresh($plan, LockMode::PESSIMISTIC_WRITE);
            $this->dtoApplier->apply($plan, $company, $dto);
        });
    }
}
