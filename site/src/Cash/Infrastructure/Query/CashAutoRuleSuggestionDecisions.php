<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Enum\Transaction\CashCategorySuggestionDecisionOutcome;
use Doctrine\DBAL\Connection;

final readonly class CashAutoRuleSuggestionDecisions
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, string> */
    public function forTransaction(string $companyId, string $transactionId): array
    {
        return $this->connection->fetchAllKeyValue(
            "SELECT rule_id::text || ':' || revision::text, outcome FROM cash_auto_rule_suggestion_decision WHERE company_id = ? AND transaction_id = ?",
            [$companyId, $transactionId],
        );
    }

    /** @return array<string, true> ключ — операция:правило:версия */
    public function forCompany(string $companyId): array
    {
        $keys = $this->connection->fetchFirstColumn(
            "SELECT transaction_id::text || ':' || rule_id::text || ':' || revision::text FROM cash_auto_rule_suggestion_decision WHERE company_id = ?",
            [$companyId],
        );

        return array_fill_keys(array_map('strval', $keys), true);
    }

    /** Called under the transaction row lock. */
    public function record(
        string $companyId,
        string $transactionId,
        string $ruleId,
        int $revision,
        string $categoryId,
        string $actorId,
        CashCategorySuggestionDecisionOutcome $outcome,
        \DateTimeImmutable $at,
    ): void {
        $this->connection->insert('cash_auto_rule_suggestion_decision', [
            'company_id' => $companyId,
            'transaction_id' => $transactionId,
            'rule_id' => $ruleId,
            'revision' => $revision,
            'category_id' => $categoryId,
            'actor_user_id' => $actorId,
            'outcome' => $outcome->value,
            'decided_at' => $at->format('Y-m-d H:i:s'),
        ]);
    }
}
