<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Response\BalanceCashExchange;
use App\Balance\Api\Response\BalanceCashIssue;
use App\Balance\Api\Response\BalanceCashReconciledAccount;
use App\Balance\Api\Response\BalanceCashReconciliation;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Infrastructure\Query\LedgerQuery;

/** Сверка для экрана: расчёт и условия — `CashReconciliation`, здесь только показ. */
final readonly class CashReconciliationView
{
    public function __construct(private LedgerQuery $query, private CashReconciliation $reconciliation)
    {
    }

    public function view(string $companyId, string $date): BalanceCashReconciliation
    {
        return $this->query->snapshot(function () use ($companyId, $date): BalanceCashReconciliation {
            $report = $this->reconciliation->report($companyId, $date);
            $currency = (string) ($this->query->book($companyId)['currency'] ?? '');
            $minor = static fn (?string $amount): ?string => null === $amount ? null : LedgerAmount::signedMinor($amount, $currency);

            return new BalanceCashReconciliation(
                $report['date'],
                $report['digest'],
                $report['matched'],
                $report['openingOk'],
                $report['manual'],
                $report['total'],
                $report['missing'],
                $report['outside'],
                $report['counts']['unassigned'],
                $report['counts']['failed'],
                $report['counts']['processing'],
                $report['counts']['ready'],
                count($report['ready']),
                $report['counts']['replace'],
                array_map(static fn (array $row): BalanceCashReconciledAccount => new BalanceCashReconciledAccount(
                    $row['name'],
                    $minor($row['opening']),
                    $minor($row['initial']),
                    $minor($row['expected']),
                    $minor($row['actual']),
                    $minor($row['difference']),
                    $row['reference'] ?? null,
                    isset($row['reference']) ? $row['opened'] : null,
                    isset($row['reference']) ? $minor($row['entry']) : null,
                    !in_array($row['reference'] ?? null, $report['awaiting'], true),
                ), $report['accounts']),
                array_map(static fn (array $row): BalanceCashExchange => new BalanceCashExchange($row['source'], $row['reference'], $row['date'], (string) $minor($row['amount'])), $report['exchanges']),
                BalanceCashIssue::listOf($report['issues']),
            );
        });
    }
}
