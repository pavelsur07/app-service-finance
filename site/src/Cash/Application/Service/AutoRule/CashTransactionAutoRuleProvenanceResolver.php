<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashTransactionAutoRuleProvenance;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Shared\Entity\AuditLog;
use App\Shared\Repository\AuditLogRepository;
use Psr\Log\LoggerInterface;

final readonly class CashTransactionAutoRuleProvenanceResolver
{
    private const AUDIT_LIMIT = 50;
    private const FIELDS = [
        'cashflowCategory',
        'projectDirection',
        'responsibilityCenterId',
    ];

    public function __construct(
        private AuditLogRepository $auditLogRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function resolve(CashTransaction $transaction): CashTransactionAutoRuleProvenance
    {
        /** @var list<AuditLog> $audits */
        $audits = $this->auditLogRepository->findBy([
            'companyId' => (string) $transaction->getCompany()->getId(),
            'entityClass' => CashTransaction::class,
            'entityId' => (string) $transaction->getId(),
        ], ['createdAt' => 'DESC'], self::AUDIT_LIMIT);
        $history = array_map(static fn (AuditLog $audit): array => [
            'second' => $audit->getCreatedAt()->format('U'),
            'diff' => $audit->getDiff(),
        ], $audits);
        if (self::AUDIT_LIMIT === count($history)) {
            $this->logger->warning('Auto-rule provenance unresolved because audit history was truncated.', [
                'companyId' => (string) $transaction->getCompany()->getId(),
                'transactionId' => (string) $transaction->getId(),
            ]);
        }

        return $this->forHistory($transaction, $history);
    }

    /**
     * @param list<CashTransaction> $transactions
     *
     * @return array<string, CashTransactionAutoRuleProvenance>
     */
    public function resolveBatch(string $companyId, array $transactions): array
    {
        $history = $this->auditLogRepository->latestChangesForEntities(
            $companyId,
            CashTransaction::class,
            array_map(static fn (CashTransaction $tx): string => (string) $tx->getId(), $transactions),
            self::AUDIT_LIMIT,
        );
        $resolved = [];
        $truncated = 0;
        foreach ($transactions as $transaction) {
            $id = (string) $transaction->getId();
            $audits = $history[$id] ?? [];
            $resolved[$id] = $this->forHistory($transaction, $audits);
            $truncated += (int) (self::AUDIT_LIMIT === count($audits));
        }

        if ($truncated > 0) {
            $this->logger->warning('Cash auto rule preview: some audit histories were truncated', [
                'companyId' => $companyId,
                'count' => $truncated,
            ]);
        }

        return $resolved;
    }

    /** @param list<array{second: string, diff: ?array<string, mixed>}> $audits */
    private function forHistory(CashTransaction $transaction, array $audits): CashTransactionAutoRuleProvenance
    {
        if (self::AUDIT_LIMIT === count($audits)) {
            return new CashTransactionAutoRuleProvenance([]);
        }

        $currentValues = [
            'cashflowCategory' => $transaction->getCashflowCategory()?->getId(),
            'projectDirection' => $transaction->getProjectDirection()?->getId(),
            'responsibilityCenterId' => $transaction->getResponsibilityCenterId(),
        ];
        $autoAssignedFields = [];
        $sources = [];

        foreach (self::FIELDS as $field) {
            [$autoAssignedFields[$field], $sources[$field]] = $this->latestChangeSource(
                $audits,
                $field,
                $currentValues[$field],
            );
        }

        return new CashTransactionAutoRuleProvenance($autoAssignedFields, $sources);
    }

    /**
     * @param list<array{second: string, diff: ?array<string, mixed>}> $audits
     *
     * @return array{bool, ?string}
     */
    private function latestChangeSource(array $audits, string $field, ?string $currentValue): array
    {
        $latestTimestamp = null;
        $latestAudits = [];

        foreach ($audits as $audit) {
            $diff = $audit['diff'];
            if (!$this->touchesField($diff, $field)) {
                continue;
            }

            $timestamp = $audit['second'];
            $latestTimestamp ??= $timestamp;
            if ($timestamp !== $latestTimestamp) {
                break;
            }

            $latestAudits[] = $diff;
        }

        if ([] === $latestAudits) {
            return [false, null];
        }

        $sources = [];
        foreach ($latestAudits as $diff) {
            if (!is_array($diff)
                || !$this->isAutomatic($diff, $field)
                || !isset($diff['changes'])
                || !array_key_exists($field, $diff['changes'])
                || ($diff['changes'][$field]['after'] ?? null) !== $currentValue) {
                return [false, null];
            }
            $sources[isset($diff['autoRules'][$field]) ? 'rule' : 'ai'] = true;
        }

        return [true, 1 === count($sources) ? array_key_first($sources) : null];
    }

    /**
     * Автоправило (`autoRules`) или автоприменённая ИИ-подсказка статьи (`aiSuggestion`).
     *
     * @param array<string, mixed> $diff
     */
    private function isAutomatic(array $diff, string $field): bool
    {
        return isset($diff['autoRules'][$field]['id'], $diff['autoRules'][$field]['revision'])
            || 'cashflowCategory' === $field && isset($diff['aiSuggestion'][$field]['id']);
    }

    /** @param array<string, mixed>|null $diff */
    private function touchesField(?array $diff, string $field): bool
    {
        return is_array($diff)
            && (array_key_exists($field, $diff)
                || isset($diff['changes']) && array_key_exists($field, $diff['changes'])
                || 'cashflowCategory' === $field && $this->setsManualCategory($diff));
    }

    /** @param array<string, mixed> $diff */
    private function setsManualCategory(array $diff): bool
    {
        $before = $diff['splits'][0] ?? null;
        $after = $diff['splits'][1] ?? null;
        if (!\is_array($before) || !\is_array($after) || 1 !== \count($after)) {
            return false;
        }

        return CashTransactionSplitSource::MANUAL->value === ($after[0]['source'] ?? null)
            && (CashTransactionSplitSource::MANUAL->value !== ($before[0]['source'] ?? null)
                || ($after[0]['category'] ?? null) !== ($before[0]['category'] ?? null)
                || 1 !== \count($before));
    }
}
