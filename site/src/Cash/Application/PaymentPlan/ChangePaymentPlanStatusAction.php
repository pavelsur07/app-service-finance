<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Переводит плановый платёж в другой статус по правилам переходов.
 */
final class ChangePaymentPlanStatusAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PaymentPlanService $paymentPlanService,
    ) {
    }

    /**
     * @throws \DomainException переход запрещён
     */
    public function __invoke(PaymentPlan $plan, string $targetStatus): void
    {
        $this->entityManager->wrapInTransaction(function () use ($plan, $targetStatus): void {
            $this->entityManager->refresh($plan, LockMode::PESSIMISTIC_WRITE);
            $this->paymentPlanService->transitionStatus($plan, $targetStatus);
        });
    }
}
