<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Application\Service\Transaction\CashAssignmentWriter;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashAssignmentObstacle;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Infrastructure\Query\CashAssignmentBatchStore;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\Company;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * План назначения статьи: точный состав, исключения с причинами и суммы. Операции не меняет.
 *
 * @phpstan-type PlanItem array{id: string, occurred_at: string, direction: string, currency: string, amount: string, description: string|null, reversal: bool}
 * @phpstan-type Total array{currency: string, direction: string, count: int, amount: string}
 */
final readonly class PrepareCashAssignmentAction
{
    public const int LIMIT = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private CashTransactionRepository $repository,
        private CashTransferRepository $transfers,
        private CashTransactionService $transactions,
        private CashAssignmentBatchStore $store,
    ) {
    }

    /**
     * @param list<string> $ids
     *
     * @return array{id: string, category: array{id: string, name: string}, items: list<PlanItem>, excluded: list<array{id: string, reason: string, message: string}>, totals: list<Total>}
     */
    public function __invoke(Company $company, string $actorId, string $categoryId, array $ids): array
    {
        $companyId = (string) $company->getId();
        $category = $this->transactions->resolveAssignableCategory($categoryId, $companyId);
        if (\in_array($category->getSystemCode(), [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED], true)) {
            throw new \DomainException('Выберите статью, а не «Нераспределено».');
        }
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        $rows = $this->repository->findForAssignment($ids, $companyId);
        // Чужая или несуществующая операция отклоняет весь запрос, не раскрывая, какая именно.
        if (\count($rows) !== \count($ids)) {
            throw new \DomainException('Список содержит недоступные операции. Обновите его.');
        }
        $transferIds = [];
        foreach ($this->transfers->findByTransactionIdsAndCompanyId($ids, $companyId) as $transfer) {
            $transferIds[(string) $transfer->getSourceTransaction()->getId()] = true;
            $transferIds[(string) $transfer->getTargetTransaction()->getId()] = true;
        }

        $flow = CashflowCategoryTreeBuilder::flow($category);
        $items = $stored = $excluded = $totals = [];
        foreach ($rows as $id => $tx) {
            $obstacle = CashAssignmentObstacle::toAssign($tx, isset($transferIds[$id]));
            if (null !== $obstacle) {
                $excluded[] = ['id' => $id, 'reason' => $obstacle->value, 'message' => $obstacle->message()];
                continue;
            }
            $direction = $tx->getDirection()->value;
            $currency = $tx->getCurrency();
            $amount = bcadd($tx->getAmount(), '0', 2);
            $items[] = [
                'id' => $id,
                'occurred_at' => $tx->getOccurredAt()->format('Y-m-d'),
                'direction' => $direction,
                'currency' => $currency,
                'amount' => $amount,
                'description' => $tx->getDescription(),
                // Сторно допустимо, но человек должен его увидеть до подтверждения.
                'reversal' => 'both' !== $flow && ('in' === $flow) !== (CashDirection::INFLOW === $tx->getDirection()),
            ];
            $stored[] = ['transaction_id' => $id, 'currency' => $currency, 'direction' => $direction, 'amount' => $amount, 'fingerprint' => CashAssignmentWriter::fingerprint($tx)];
            $total = $totals[$currency.$direction] ?? ['currency' => $currency, 'direction' => $direction, 'count' => 0, 'amount' => '0.00'];
            $totals[$currency.$direction] = array_replace($total, [
                'count' => $total['count'] + 1,
                'amount' => Money::fromString($total['amount'], $currency)->add(Money::fromString($amount, $currency))->toDecimalString(),
            ]);
        }
        ksort($totals);

        $planId = Uuid::uuid7()->toString();
        $this->em->wrapInTransaction(fn () => $this->store->create($companyId, $planId, $actorId, (string) $category->getId(), $category->getName(), $flow, $stored));

        return [
            'id' => $planId,
            'category' => ['id' => (string) $category->getId(), 'name' => $category->getName()],
            'items' => $items,
            'excluded' => $excluded,
            'totals' => array_values($totals),
        ];
    }
}
