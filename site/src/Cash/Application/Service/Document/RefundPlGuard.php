<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Document;

use App\Cash\Domain\Event\CashSettlementSourceChanging;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Finance\Domain\Event\FinanceSettlementSourceChanging;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class RefundPlGuard
{
    public function __construct(private Connection $db)
    {
    }

    public function assertStandalone(CashTransaction $tx): void
    {
        $id = $tx->getId();
        if ($this->db->fetchOne('SELECT 1 FROM cash_refund WHERE company_id = ? AND (original_id = ? OR refund_id = ?)', [$tx->getCompany()->getId(), $id, $id])) {
            throw new \DomainException('Операция связана с возвратом. Выберите решение по ОПиУ в разделе «Возвраты» карточки ДДС.');
        }
        if ($tx->getSingleSplitCategory()?->getPlCategory()?->getFlow()->isRefundFor($tx->getDirection())) {
            throw new \DomainException('Для сторно сначала свяжите возврат с исходной оплатой в разделе «Возвраты».');
        }
    }

    #[AsEventListener]
    public function onCashChange(CashSettlementSourceChanging $event): void
    {
        if ($event->materialChange && $this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM cash_refund l
            JOIN cash_refund_pl p ON p.company_id = l.company_id AND p.refund_id = l.refund_id
            WHERE l.company_id = :company AND :id IN (l.original_id, l.refund_id)
            SQL, ['company' => $event->companyId, 'id' => $event->sourceId])) {
            throw new \DomainException('Сначала отмените решение по ОПиУ в разделе «Возвраты» карточки ДДС.');
        }
    }

    #[AsEventListener]
    public function onDocumentChange(FinanceSettlementSourceChanging $event): void
    {
        if ($event->materialChange && $this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM documents d
            JOIN cash_refund l ON l.company_id = d.company_id AND d.cash_transaction_id IN (l.original_id, l.refund_id)
            JOIN cash_refund_pl p ON p.company_id = l.company_id AND p.refund_id = l.refund_id
            WHERE d.company_id = :company AND d.id = :id
            SQL, ['company' => $event->companyId, 'id' => $event->sourceId])) {
            throw new \DomainException('Документ защищён решением по возврату. Сначала отмените решение в карточке ДДС.');
        }
    }
}
