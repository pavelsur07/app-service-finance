<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\DTO\PaymentPlanDTO;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanDtoApplier;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanHistory;
use App\Cash\Application\Service\PaymentPlan\TimelinePlanEditor;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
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
        private readonly PaymentPlanHistory $history,
    ) {
    }

    public function __invoke(PaymentPlan $plan, Company $company, PaymentPlanDTO $dto, string $actor): void
    {
        $this->entityManager->wrapInTransaction(function () use ($plan, $company, $dto, $actor): void {
            $this->entityManager->refresh($plan, LockMode::PESSIMISTIC_WRITE);
            $previous = $this->history->state($plan);
            $date = \DateTimeImmutable::createFromInterface($dto->expectedAt ?? $dto->plannedAt)->setTime(0, 0);
            $moved = $previous['date'] !== $date->format('Y-m-d');
            if ($moved) {
                TimelinePlanEditor::validateMove($plan->isFrozen() || in_array($plan->getStatus(), [PaymentPlanStatus::PAID, PaymentPlanStatus::CANCELED], true), $date, new \DateTimeImmutable('today'));
            }
            $this->dtoApplier->apply($plan, $company, $dto);
            if ($moved) {
                $this->entityManager->flush();
                $this->history->record($plan, $actor, $previous);
            }
        });
    }
}
