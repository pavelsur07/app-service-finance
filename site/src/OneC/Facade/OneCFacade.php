<?php

declare(strict_types=1);

namespace App\OneC\Facade;

use Doctrine\DBAL\Connection;

final readonly class OneCFacade
{
    public function __construct(private Connection $db)
    {
    }

    /** Проверять после блокировки денежного счёта в транзакции привязки. */
    public function hasStatementLink(string $companyId, string $moneyAccountId): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM onec_bank_account a JOIN onec_connection c ON c.id = a.connection_id WHERE c.company_id = ? AND a.money_account_id = ?',
            [$companyId, $moneyAccountId],
        );
    }
}
