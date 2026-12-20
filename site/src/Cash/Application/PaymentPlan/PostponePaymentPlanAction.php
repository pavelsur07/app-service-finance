<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\PaymentPlanHistory;
use App\Cash\Application\Service\PaymentPlan\TimelinePlanEditor;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Переносит плановый платёж на заданное число дней. Платёж без даты не трогает.
 */
final class PostponePaymentPlanAction
{
    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly PaymentPlanHistory $history)
    {
    }

    public function __invoke(PaymentPlan $plan, int $days, string $actor): void
    {
        if (null === $plan->getPlannedAt()) {
            return;
        }
        $this->entityManager->wrapInTransaction(function () use ($plan, $days, $actor): void {
            $this->entityManager->refresh($plan, LockMode::PESSIMISTIC_WRITE);
            $previous = $this->history->state($plan);
            $old = $plan->getPlannedAt() ?? throw new \DomainException('Дата уже изменена.');
            $date = $old->modify(sprintf('+%d days', $days));
            TimelinePlanEditor::validateMove($days <= 0 || $plan->isFrozen() || in_array($plan->getStatus(), [PaymentPlanStatus::PAID, PaymentPlanStatus::CANCELED], true), $date, new \DateTimeImmutable('today'));
            $plan->setPlannedAt($date);
            $this->entityManager->flush();
            $this->history->record($plan, $actor, $previous);
        });
    }
}
