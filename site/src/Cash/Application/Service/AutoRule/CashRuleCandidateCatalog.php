<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashAiRuleProposal;
use App\Cash\Application\DTO\CashRuleHistoryReport;
use App\Cash\Application\DTO\CashTransactionAutoRuleCandidate;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Infrastructure\Query\CashRuleCandidateDismissals;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery as History;

final readonly class CashRuleCandidateCatalog
{
    private const AI_LIMIT = 50;

    public function __construct(
        private History $history,
        private CashRuleHistoryCandidates $verified,
        private CashCategorizationQuery $categorization,
        private CashRuleCandidateDismissals $dismissals,
    ) {
    }

    /** @param array<string, true> $dismissed
     * @return array{list<CashTransactionAutoRuleCandidate>, bool}
     */
    public function strict(string $companyId, \DateTimeImmutable $today, array $dismissed): array
    {
        $from = $today->modify('-'.History::PERIOD_DAYS.' days');

        return $this->visible(
            fn (int $limit, int $offset): array => $this->history->findForCompany($companyId, $from, $today, $limit, $offset),
            $dismissed, History::MAX_CANDIDATES,
        );
    }

    /** @param array<string, true> $dismissed */
    public function verified(string $companyId, \DateTimeImmutable $today, array $dismissed): CashRuleHistoryReport
    {
        return $this->verified->report($companyId, $today, $dismissed);
    }

    /**
     * @param array<string, true> $dismissed
     *
     * @return array{list<CashAiRuleProposal>, bool}
     */
    public function ai(string $companyId, array $dismissed): array
    {
        return $this->visible(
            fn (int $limit, int $offset): array => $this->categorization->findRuleProposals($companyId, limit: $limit, offset: $offset),
            $dismissed, self::AI_LIMIT,
        );
    }

    public function find(string $companyId, string $key): ?CashTransactionAutoRuleCandidate
    {
        $today = new \DateTimeImmutable('today');
        $dismissed = $this->dismissals->keys($companyId);
        [$strict] = $this->strict($companyId, $today, $dismissed);
        $matchesKey = static fn (CashTransactionAutoRuleCandidate $item): bool => $item->key() === $key;

        return array_find($strict, $matchesKey)
            ?? array_find($this->verified($companyId, $today, $dismissed)->candidates, $matchesKey);
    }

    /**
     * @template T of CashTransactionAutoRuleCandidate|CashAiRuleProposal
     *
     * @param callable(int, int): list<T> $fetch
     * @param array<string, true> $dismissed
     *
     * @return array{list<T>, bool}
     */
    private function visible(callable $fetch, array $dismissed, int $limit): array
    {
        $items = [];
        $pageSize = $limit + 1;
        for ($offset = 0; \count($items) <= $limit; $offset += $pageSize) {
            $page = $fetch($pageSize, $offset);
            foreach ($page as $candidate) {
                if (!isset($dismissed[$candidate->key()])) {
                    $items[] = $candidate;
                }
            }
            if (\count($page) < $pageSize) {
                break;
            }
        }

        return [\array_slice($items, 0, $limit), \count($items) > $limit];
    }
}
