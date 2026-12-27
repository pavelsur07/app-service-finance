<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

/**
 * Последнее назначение пользователя для экрана: итог, отмена, черновик правила.
 *
 * @phpstan-import-type Batch from CashAssignmentBatchStore
 * @phpstan-import-type Total from CashAssignmentBatchStore
 *
 * @phpstan-type View array{id: string, company_id: string, category: array{id: string, name: string}, count: int, totals: list<Total>, undone: bool, rule_id: string|null}
 */
final readonly class CashAssignmentBatchQuery
{
    public function __construct(private CashAssignmentBatchStore $store)
    {
    }

    /** @return View|null */
    public function last(string $companyId, string $actorId): ?array
    {
        return $this->view($companyId, $this->store->last($companyId, $actorId));
    }

    /** @return View|null */
    public function find(string $companyId, string $actorId, string $id): ?array
    {
        return $this->view($companyId, $this->store->find($companyId, $actorId, $id));
    }

    /**
     * @param Batch|null $batch
     *
     * @return View|null
     */
    private function view(string $companyId, ?array $batch): ?array
    {
        if (null === $batch) {
            return null;
        }
        $totals = $this->store->appliedTotals($companyId, $batch['id']);

        return [
            'id' => $batch['id'],
            // Экран сверяет её со своей: компанию могли сменить в соседней вкладке.
            'company_id' => $companyId,
            'category' => ['id' => $batch['category_id'], 'name' => $batch['category_name']],
            'count' => array_sum(array_column($totals, 'count')),
            'totals' => $totals,
            'undone' => null !== $batch['undone_at'],
            'rule_id' => $batch['rule_id'],
        ];
    }
}
