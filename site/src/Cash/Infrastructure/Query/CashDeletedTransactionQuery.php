<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashDeletedTransactionListResponse;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Http\CashTransactionPage;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;

/** Страница удалённых операций ДДС. Запросов — постоянное число на страницу. */
final readonly class CashDeletedTransactionQuery
{
    public function __construct(
        private CashTransactionAuditQuery $audit,
        private CashTransactionRepository $transactions,
        private CashTransferRepository $transfers,
        private CashTransactionPage $page,
    ) {
    }

    public function page(string $companyId, int $page): CashDeletedTransactionListResponse
    {
        $pager = $this->transactions->paginateDeletedByCompany($companyId, $page, CashPageRequest::LIMIT);
        /** @var list<CashTransaction> $transactions */
        $transactions = array_values(iterator_to_array($pager->getCurrentPageResults()));
        $this->transactions->warmSplits($transactions);
        $ids = array_map(static fn (CashTransaction $tx): string => (string) $tx->getId(), $transactions);
        $authors = $this->audit->deletionAuthors($companyId, $ids);
        $transferByLeg = $this->page->mapTransfersToLegIds($this->transfers->findByTransactionIdsAndCompanyId($ids, $companyId));

        return new CashDeletedTransactionListResponse(
            array_map(static function (CashTransaction $tx) use ($transferByLeg, $authors): array {
                $transfer = $transferByLeg[(string) $tx->getId()] ?? null;

                return [
                    'id' => (string) $tx->getId(),
                    'deleted_by' => $authors[(string) $tx->getId()] ?? null,
                    'deleted_at' => $tx->getDeletedAt()?->format(\DateTimeInterface::ATOM),
                    'occurred_at' => $tx->getOccurredAt()->format('Y-m-d'),
                    'amount' => $tx->getAmount(),
                    'currency' => $tx->getCurrency(),
                    'direction' => $tx->getDirection()->value,
                    'account' => $tx->getMoneyAccount()->getName(),
                    'categories' => array_values(array_map(static fn (CashTransactionSplit $split): string => $split->getCashflowCategory()->getName(), $tx->getSplits()->toArray())),
                    'counterparty' => $tx->getCounterparty()?->getDisplayName() ?? $tx->getCounterparty()?->getName(),
                    'description' => $tx->getDescription(),
                    'transfer_id' => null === $transfer ? null : (string) $transfer->getId(),
                ];
            }, $transactions),
            $pager->getNbResults(),
            $page,
            CashPageRequest::LIMIT,
        );
    }
}
