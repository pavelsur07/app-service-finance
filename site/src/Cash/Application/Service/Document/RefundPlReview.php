<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Document;

use App\Cash\Application\DTO\RefundPlPlan;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Finance\Entity\Document;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLFlow;
use Doctrine\DBAL\Connection;

final readonly class RefundPlReview
{
    public function __construct(
        private Connection $db,
        private CashTransactionRepository $transactions,
        private CashTransactionService $cash,
        private CashTransactionToDocumentService $documents,
    ) {
    }

    /** @phpstan-impure */
    public function plan(string $companyId, string $refundId): RefundPlPlan
    {
        $pair = $this->db->fetchAssociative(<<<'SQL'
            SELECT l.original_id, p.decision, p.decided_at FROM cash_refund l
            LEFT JOIN cash_refund_pl p ON p.company_id = l.company_id AND p.refund_id = l.refund_id
            WHERE l.company_id = ? AND l.refund_id = ?
            SQL, [$companyId, $refundId]);
        if (!$pair) {
            throw new \DomainException('Связь возврата с оплатой не найдена.');
        }
        $original = $this->transaction($companyId, $pair['original_id']);
        $refund = $this->transaction($companyId, $refundId);
        if ($original->getDirection() === $refund->getDirection() || $original->getCurrency() !== $refund->getCurrency()
            || null === $original->getCounterparty() || $original->getCounterparty() !== $refund->getCounterparty()
            || $original->getOccurredAt() > $refund->getOccurredAt()) {
            throw new \DomainException('Проверьте реквизиты оплаты и возврата.');
        }

        // Учитываем и старые документы без решения, чтобы повторно не использовать признанную сумму.
        $others = $this->db->fetchAssociative(<<<'SQL'
            SELECT COALESCE(SUM(t.amount) FILTER (WHERE p.decision = 'exclude'), 0) AS excluded,
                   COALESCE(SUM(doc.total), 0) AS reversed,
                   COUNT(*) FILTER (WHERE p.decision IS NULL) AS pending
            FROM cash_refund l
            JOIN cash_transaction t ON t.id = l.refund_id AND t.company_id = l.company_id
            LEFT JOIN cash_refund_pl p ON p.refund_id = l.refund_id AND p.company_id = l.company_id
            LEFT JOIN LATERAL (
                SELECT SUM(ABS(o.amount)) AS total FROM documents d JOIN document_operations o ON o.document_id = d.id
                WHERE d.company_id = l.company_id AND d.cash_transaction_id = t.id AND d.deleted_at IS NULL AND d.status = 'ACTIVE'
            ) doc ON true
            WHERE l.company_id = ? AND l.original_id = ? AND l.refund_id <> ?
            SQL, [$companyId, $original->getId(), $refundId]) ?: throw new \LogicException();
        $source = $this->document($original);
        $reversal = $this->document($refund);
        $line = $source?->getOperations()->first() ?: null;
        $back = $reversal?->getOperations()->first() ?: null;
        $category = $line?->getCategory() ?? $original->getSingleSplitCategory()?->getPlCategory();
        if (null !== $category && $category->getCompany() !== $original->getCompany()) {
            throw new \DomainException('Проверьте статью ОПиУ компании.');
        }
        $flow = $category?->getFlow();
        $amount = $refund->getAmount();
        $limit = bcsub($original->getAmount(), $others['excluded'], 2);
        $recognition = 'exclude' === $pair['decision'] ? bcsub($limit, $amount, 2) : $limit;
        $recognized = $line?->getAmount() ?? $recognition;
        $available = bcsub(bcsub($recognized, $others['reversed'], 2), $back?->getAmount() ?? '0', 2);
        $project = null === $source ? $this->documents->resolveProjectDirection($original) : ($line?->getProjectDirection() ?? $source->getProjectDirection());
        $canRecognize = (null !== $line || null !== $project) && null !== $flow && PLFlow::NONE !== $flow && !$flow->isRefundFor($original->getDirection())
            && $category->getCompany() === $original->getCompany()
            && (null !== $line || $original->getSingleSplitCategory()?->isAllowPlDocument())
            && bccomp($recognized, '0', 2) > 0 && bccomp($recognized, $recognition, 2) <= 0;
        $center = null === $source ? $original->getResponsibilityCenterId() : ($line?->getResponsibilityCenterId() ?? $source->getResponsibilityCenterId());
        $different = $category !== $refund->getSingleSplitCategory()?->getPlCategory()
            || $project !== $this->documents->resolveProjectDirection($refund) || $center !== $refund->getResponsibilityCenterId();
        $matches = null === $back
            ? (bool) $refund->getSingleSplitCategory()?->isAllowPlDocument()
            : $category === $back->getCategory() && 0 === bccomp($amount, $back->getAmount(), 2)
                && $project === ($back->getProjectDirection() ?? $reversal->getProjectDirection())
                && $center === ($back->getResponsibilityCenterId() ?? $reversal->getResponsibilityCenterId());

        $choices = [];
        if (null !== $pair['decision']) {
            $choices[] = 'reset';
            if ('exclude' === $pair['decision'] && !$source && !$back && $canRecognize && 0 === (int) $others['pending']) {
                $choices[] = 'balance';
            }
        } else {
            if (!$back && bccomp($line?->getAmount() ?? '0', bcsub($limit, $amount, 2), 2) <= 0) {
                $choices[] = 'exclude';
            }
            if ($canRecognize && !$back) {
                $choices[] = 'keep';
            }
            // Если возврат уже исключён из признанной суммы, повторное сторно занизит расход.
            $alreadyNet = $line && !$back && bccomp($recognized, bcsub($limit, $amount, 2), 2) <= 0;
            if (!$alreadyNet && $canRecognize && $matches && bccomp($available, $back ? '0' : $amount, 2) >= 0) {
                $choices[] = 'reverse';
            }
        }
        $version = hash('sha256', serialize([
            $companyId, $pair, $others, $refundId, $original->getAmount(), $amount, $original->getCurrency(),
            $original->getDirection(), $original->getCounterparty()->getId(), $category?->getId(), $flow,
            $original->getOccurredAt()->format('Y-m-d'), $refund->getOccurredAt()->format('Y-m-d'), $source?->getId(), $reversal?->getId(),
            $source?->getDate()->format('Y-m-d'), $reversal?->getDate()->format('Y-m-d'),
            $recognized, $available, $project?->getId(), $center, $choices, $different,
            $refund->getSingleSplitCategory()?->getId(), $refund->getProjectDirection()?->getId(), $refund->getResponsibilityCenterId(),
        ]));

        return new RefundPlPlan($original, $refund, $source, $reversal, $category, $pair['decision'], $recognition, $available, $choices, $version, $different);
    }

    private function transaction(string $companyId, string $id): CashTransaction
    {
        $tx = $this->transactions->findOneByIdAndCompanyId($id, $companyId);
        if (!$tx || $tx->isDeleted() || $tx->isTransfer() || $tx->getCounterparty()?->getCompany() !== $tx->getCompany()) {
            throw new \DomainException('Проверьте операцию и контрагента.');
        }
        $this->cash->assertNotLockedForCompany($tx->getCompany(), $tx->getOccurredAt());

        return $tx;
    }

    private function document(CashTransaction $tx): ?Document
    {
        $found = null;
        foreach ($tx->getDocuments() as $doc) {
            if ($doc->isDeleted()) {
                continue;
            }
            $this->cash->assertNotLockedForCompany($tx->getCompany(), $doc->getDate());
            $op = $doc->getOperations()->first();
            if ($found || $doc->getCompany() !== $tx->getCompany() || $doc->getCounterparty() !== $tx->getCounterparty()
                || DocumentStatus::ACTIVE !== $doc->getStatus() || DocumentType::CASHFLOW_EXPENSE !== $doc->getType()
                || !$op || 1 !== $doc->getOperations()->count() || $op->getCategory()?->getCompany() !== $tx->getCompany()
                || bccomp($op->getAmount(), '0', 2) <= 0) {
                throw new \DomainException('Проверьте ОПиУ. Для автоматической сверки нужен один активный документ с одной положительной строкой и тем же контрагентом.');
            }
            $found = $doc;
        }

        return $found;
    }
}
