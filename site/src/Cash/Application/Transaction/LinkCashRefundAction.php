<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Infrastructure\Query\CashRefundQuery;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final readonly class LinkCashRefundAction
{
    public function __construct(private Connection $db, private CashRefundQuery $query, private \App\Deals\Facade\DealsFacade $deals)
    {
    }

    public function __invoke(string $companyId, string $originalId, string $refundId, bool $link, string $version): bool
    {
        if (!Uuid::isValid($originalId) || !Uuid::isValid($refundId)) {
            return false;
        }

        return $this->db->transactional(function () use ($companyId, $originalId, $refundId, $link, $version): bool {
            $this->db->fetchOne('SELECT id FROM companies WHERE id = ? FOR SHARE', [$companyId]);
            // Единый порядок блокировки для двух встречных запросов. Остаток читаем новым запросом после ожидания.
            $ids = $this->db->fetchFirstColumn(<<<'SQL'
                SELECT t.id FROM cash_transaction t JOIN companies c ON c.id = t.company_id
                WHERE t.company_id = ? AND t.id IN (?, ?) AND t.deleted_at IS NULL
                    AND (c.finance_lock_before IS NULL OR t.occurred_at::date >= c.finance_lock_before::date)
                ORDER BY t.id FOR UPDATE OF t
                SQL, [$companyId, $originalId, $refundId]);
            if (2 !== count($ids)) {
                return false;
            }
            $pair = ['company_id' => $companyId, 'original_id' => $originalId, 'refund_id' => $refundId];
            if (!$link) {
                if ($this->query->hasPlProtection($companyId, $refundId)) {
                    return false;
                }

                return 1 === $this->db->delete('cash_refund', $pair);
            }
            if ($this->db->fetchOne('SELECT 1 FROM cash_refund WHERE company_id = ? AND original_id = ? AND refund_id = ?', array_values($pair))) {
                return true;
            }
            $candidate = $this->query->candidates($companyId, $refundId, $originalId)[0] ?? null;
            if (null === $candidate || $version !== $candidate['version']) {
                return false;
            }
            try {
                $this->deals->assertCashAvailable($companyId, $originalId);
                $this->deals->assertCashAvailable($companyId, $refundId);
                $this->deals->assertUnallocatedCash($companyId, $originalId);
                $this->deals->assertUnallocatedCash($companyId, $refundId);
            } catch (\DomainException) {
                return false;
            }
            $this->db->insert('cash_refund', $pair);

            return true;
        });
    }
}
