<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

use App\Cash\Entity\PaymentPlan\PaymentPlan;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final readonly class PaymentPlanHistory
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array<string,mixed> */
    public function state(PaymentPlan $plan): array
    {
        return [
            'currency' => $plan->getCurrency(), 'date' => $plan->getPlannedAt()?->format('Y-m-d'), 'account' => $plan->getMoneyAccount()?->getId(),
            'counterparty' => $plan->getCounterparty()?->getId(), 'category' => $plan->getCashflowCategory()->getId(),
            'type' => $plan->getType()->value, 'status' => $plan->getStatus()->value, 'amount' => $plan->getAmount(),
            'comment' => $plan->getComment(), 'frozen' => $plan->isFrozen(),
        ];
    }

    /** @param array<string,mixed> $previous */
    public function record(PaymentPlan $plan, string $actor, array $previous, ?string $batch = null): void
    {
        $this->db->insert('payment_plan_change', [
            'company_id' => $plan->getCompany()->getId(), 'actor_id' => $actor, 'batch_id' => $batch ?? Uuid::uuid7()->toString(),
            'plan_id' => $plan->getId(), 'version' => $plan->getVersion(), 'old_date' => $previous['date'] ?? null,
            'new_date' => $plan->getPlannedAt()?->format('Y-m-d'), 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'previous' => json_encode($previous, \JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return array<string,array<string,mixed>> */
    public function last(string $companyId, string $actor, string $token): array
    {
        $rows = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT plan_id, previous, version FROM payment_plan_change h
            WHERE company_id = :company AND actor_id = :actor AND batch_id = :batch AND NOT undone
            AND NOT EXISTS (SELECT 1 FROM payment_plan_change later WHERE later.company_id=h.company_id
              AND later.actor_id=h.actor_id AND later.batch_id>h.batch_id)
            ORDER BY plan_id FOR UPDATE
            SQL, ['company' => $companyId, 'actor' => $actor, 'batch' => $token]);
        if (!$rows) {
            throw new \DomainException('Отменить можно только последнее действие.');
        }

        return $rows;
    }

    public function undo(string $companyId, string $actor, string $token): void
    {
        $this->db->update('payment_plan_change', ['undone' => 1], ['company_id' => $companyId, 'actor_id' => $actor, 'batch_id' => $token]);
    }
}
