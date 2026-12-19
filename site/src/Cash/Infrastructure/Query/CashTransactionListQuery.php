<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Api\Request\CashTransactionListRequest;
use App\Cash\Api\Response\CashTransactionListResponse;
use App\Cash\Api\Response\CashTransactionRowResponse;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Http\CashTransactionPage;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\Company;

/**
 * Страница списка операций ДДС для острова: та же выборка, что у HTML-страницы,
 * и готовые значения строки. Запросов — постоянное число на страницу.
 */
final readonly class CashTransactionListQuery
{
    public function __construct(
        private CashTransactionRepository $transactions,
        private CashTransferRepository $transfers,
        private CashTransactionPage $page,
        private CashCategorizationQuery $categorization,
    ) {
    }

    public function page(Company $company, CashTransactionListRequest $request): CashTransactionListResponse
    {
        $filters = $request->filters();
        $categories = null;
        if ($filters['categoryId']) {
            $categories = '1' === $filters['includeChildren'] ? $this->transactions->categoryWithDescendantIds($company, $filters['categoryId']) : [$filters['categoryId']];
        }
        $pager = $this->transactions->paginateByCompanyWithFilters($company, $filters, $request->page, $request->limit);
        /** @var list<CashTransaction> $transactions */
        $transactions = array_values(iterator_to_array($pager->getCurrentPageResults()));

        return new CashTransactionListResponse(
            $this->rows((string) $company->getId(), $transactions, $categories),
            $pager->getNbResults(),
            $request->page,
            $request->limit,
            $this->transactions->countUnallocated($company, $filters),
            $this->transactions->totals($company, $filters),
        );
    }

    /**
     * @param list<string>|null $categories
     * @param list<CashTransaction> $transactions
     *
     * @return list<CashTransactionRowResponse>
     */
    private function rows(string $companyId, array $transactions, ?array $categories): array
    {
        if ([] === $transactions) {
            return [];
        }
        $this->transactions->warmSplits($transactions);
        $this->transactions->warmDocuments($transactions);
        $ids = array_map(static fn (CashTransaction $tx): string => (string) $tx->getId(), $transactions);
        $transferByLeg = $this->page->mapTransfersToLegIds($this->transfers->findByTransactionIdsAndCompanyId($ids, $companyId));
        $suggestions = $this->categorization->shownSuggestions($companyId, $ids);
        $autoApplied = $this->categorization->autoAppliedConfidence($companyId, $ids);

        $rows = [];
        foreach ($transactions as $tx) {
            $id = (string) $tx->getId();
            $suggestion = $suggestions[$id] ?? null;
            $transfer = $transferByLeg[$id] ?? null;
            $splits = $tx->getSplits();
            $first = $splits->first();
            $category = 1 === $splits->count() && $first instanceof CashTransactionSplit ? $first->getCashflowCategory() : null;
            $matched = null;
            if (null !== $categories) {
                $matched = '0.00';
                foreach ($splits as $split) {
                    if (in_array($split->getCashflowCategory()->getId(), $categories, true)) {
                        $matched = bcadd($matched, $split->getAmount(), 2);
                    }
                }
            }
            $status = self::pnlStatus($tx);
            $rows[] = new CashTransactionRowResponse(
                id: $id,
                categoryId: $category?->getId(),
                centerId: $tx->getResponsibilityCenterId(),
                matchedAmount: $matched,
                unallocated: null === $transfer && ($splits->isEmpty() || in_array($category?->getSystemCode(), [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED], true)),
                pnlReason: 'unavailable' !== $status ? null : match (true) {
                    null !== $transfer || $tx->isTransfer() => 'Для перевода документ ОПиУ не создаётся.',
                    $splits->isEmpty() => 'Сначала назначьте статью ДДС.',
                    $splits->count() > 1 => 'Операция разбита на несколько статей.',
                    !$tx->getRemainingMoney()->isPositive() => 'Нет остатка для разнесения.',
                    default => 'Статья ДДС не допускает создание документа ОПиУ.',
                },
                occurredAt: $tx->getOccurredAt()->format('Y-m-d'),
                amount: $tx->getAmount(),
                currency: $tx->getCurrency(),
                direction: $tx->getDirection()->value,
                account: ['id' => (string) $tx->getMoneyAccount()->getId(), 'name' => $tx->getMoneyAccount()->getName()],
                categories: array_values(array_map(static fn (CashTransactionSplit $split): string => $split->getCashflowCategory()->getName(), $tx->getSplits()->toArray())),
                splitsCount: $tx->getSplits()->count(),
                project: null === $tx->getProjectDirection() ? null : ['id' => (string) $tx->getProjectDirection()->getId(), 'name' => $tx->getProjectDirection()->getName()],
                counterparty: null === $tx->getCounterparty() ? null : ['id' => (string) $tx->getCounterparty()->getId(), 'name' => $tx->getCounterparty()->getDisplayName() ?? $tx->getCounterparty()->getName()],
                description: $tx->getDescription(),
                transferId: self::transferId($transfer),
                pnlStatus: $status,
                createFrom: self::createFrom($tx),
                aiSuggestion: null === $suggestion ? null : [
                    'id' => $suggestion->id,
                    'category_name' => $suggestion->categoryName,
                    'confidence_percent' => $suggestion->confidencePercent,
                    'needs_review' => $suggestion->needsReview,
                ],
                aiAutoAppliedConfidence: $autoApplied[$id] ?? null,
            );
        }

        return $rows;
    }

    private static function transferId(?CashTransfer $transfer): ?string
    {
        return null === $transfer ? null : (string) $transfer->getId();
    }

    /**
     * Колонка «ОПиУ»: нарушенный маппинг → разнесено полностью → можно создать → недоступно.
     * Документ ОПиУ строится из одной категории (решение D1): предлагаем его только при одной строке разбивки.
     */
    private static function pnlStatus(CashTransaction $tx): string
    {
        $remaining = $tx->getRemainingMoney();
        if ($tx->isHasViolatedDocument()) {
            return 'violated';
        }
        if ($remaining->isZero() && !$tx->getDocuments()->isEmpty()) {
            return 'done';
        }
        $first = $tx->getSplits()->first();
        if (!$tx->isTransfer() && 1 === $tx->getSplits()->count() && $first instanceof CashTransactionSplit
            && $first->getCashflowCategory()->isAllowPlDocument() && $remaining->isPositive()) {
            return 'available';
        }

        return 'unavailable';
    }

    /**
     * @return array{allowed: bool, reason: string|null}|null
     */
    private static function createFrom(CashTransaction $tx): ?array
    {
        if ($tx->isTransfer()) {
            return null;
        }
        if ($tx->isHasViolatedDocument()) {
            return ['allowed' => false, 'reason' => 'Сначала исправьте маппинг категорий ОПиУ'];
        }
        if (!$tx->getRemainingMoney()->isPositive()) {
            return ['allowed' => false, 'reason' => 'Транзакция уже полностью разнесена'];
        }

        return ['allowed' => true, 'reason' => null];
    }
}
