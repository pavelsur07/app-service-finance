<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

/**
 * @phpstan-type PhraseMatches array{
 *     target: int,
 *     other: int,
 *     excludedTarget: int,
 *     excludedOther: int,
 *     examples: array{target: list<CashRulePhraseExample>, other: list<CashRulePhraseExample>, excludedTarget: list<CashRulePhraseExample>, excludedOther: list<CashRulePhraseExample>},
 *     otherByCategory: array<string, int>
 * }
 */
final readonly class CashRulePhraseReview
{
    /**
     * @param PhraseMatches $checking
     * @param PhraseMatches|null $prior
     */
    public function __construct(
        public ?CashTransactionAutoRuleCandidate $candidate,
        public array $checking,
        public ?array $prior,
        public ?string $priorFrom,
        public ?CashRuleCandidateEvidence $evidence,
        public bool $exclusion,
        public bool $sourceRuleChanged,
    ) {
    }
}
