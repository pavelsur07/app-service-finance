<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Infrastructure\Query\CashRefundQuery;
use App\Company\Security\ModuleAccess;
use App\Finance\Entity\Document;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * @phpstan-import-type Link from CashRefundQuery
 * @phpstan-import-type Candidate from CashRefundQuery
 */
final readonly class CashTransactionPage
{
    public function __construct(private CashRefundQuery $refunds, private AuthorizationCheckerInterface $access)
    {
    }

    /**
     * @return array{showRefunds:bool, canLink:bool, refundLinks:list<Link>, candidates:list<Candidate>, refundPage:int, moreRefunds:bool}
     */
    public function refundSection(CashTransaction $tx, int $page, ?CashTransfer $transfer = null): array
    {
        $visible = null === $transfer && !$tx->isTransfer() && !$tx->isDeleted() && $this->access->isGranted(ModuleAccess::FINANCE_READ);
        $canLink = $visible && $this->access->isGranted(ModuleAccess::FINANCE_WRITE);
        $companyId = (string) $tx->getCompany()->getId();
        $id = (string) $tx->getId();
        $links = $visible ? $this->refunds->links($companyId, $id) : [];
        $page = max(1, min($page, 2147483647));
        $candidates = $canLink && [] === $links && null !== $tx->getCounterparty()
            ? $this->refunds->candidates($companyId, $id, page: $page) : [];

        return [
            'showRefunds' => $visible,
            'canLink' => $canLink,
            'refundLinks' => $links,
            'candidates' => array_slice($candidates, 0, CashRefundQuery::PAGE_SIZE),
            'refundPage' => $page,
            'moreRefunds' => count($candidates) > CashRefundQuery::PAGE_SIZE,
        ];
    }

    public function canCreatePnlDocument(CashTransaction $transaction): bool
    {
        $category = $transaction->getCashflowCategory();

        return $transaction->getSplits()->count() <= 1
            && $transaction->getRemainingMoney()->isPositive()
            && $category instanceof CashflowCategory
            && $category->isAllowPlDocument();
    }

    /**
     * «Создать на основании» в списке и карточке; null — действие не показывается.
     *
     * @return array{allowed: bool, reason: string|null}|null
     */
    public static function createFrom(CashTransaction $tx): ?array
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

    /**
     * @return Document[]
     */
    public function getDocumentsForTransaction(CashTransaction $transaction): array
    {
        $documents = array_values(array_filter(
            $transaction->getDocuments()->toArray(),
            static fn (Document $document): bool => !$document->isDeleted(),
        ));

        usort(
            $documents,
            static fn (Document $a, Document $b): int => $b->getDate() <=> $a->getDate(),
        );

        return $documents;
    }

    /**
     * @param list<CashTransfer> $transfers
     *
     * @return array<string, CashTransfer>
     */
    public function mapTransfersToLegIds(array $transfers): array
    {
        $map = [];
        foreach ($transfers as $transfer) {
            $map[(string) $transfer->getSourceTransaction()->getId()] = $transfer;
            $map[(string) $transfer->getTargetTransaction()->getId()] = $transfer;
        }

        return $map;
    }
}
