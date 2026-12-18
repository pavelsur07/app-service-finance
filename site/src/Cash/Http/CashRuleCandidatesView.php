<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashAiRuleProposal;
use App\Cash\Application\DTO\CashRuleHistoryReport;
use App\Cash\Application\DTO\CashRulePhraseReview;
use App\Cash\Application\DTO\CashRulePhraseTarget;
use App\Cash\Application\DTO\CashTransactionAutoRuleCandidate;

/** Кандидаты автоправил компании: строгие, с проверкой на периоде, поиск фраз, предложения ИИ. Отклонённые уже убраны. */
final readonly class CashRuleCandidatesView
{
    /**
     * @param list<CashRulePhraseTarget> $phraseTargets
     * @param list<CashRulePhraseTarget> $phraseSearches
     * @param array<string, true> $dismissed
     * @param list<CashTransactionAutoRuleCandidate> $candidates
     * @param list<CashAiRuleProposal> $aiProposals
     */
    public function __construct(
        public string $companyId,
        public bool $phraseAvailable,
        public ?CashRulePhraseTarget $refinement,
        public array $phraseTargets,
        public array $phraseSearches,
        public array $dismissed,
        public ?CashRulePhraseReview $phraseReview,
        public string $selectedSearch,
        public bool $phraseDismissed,
        public array $candidates,
        public bool $strictTruncated,
        public CashRuleHistoryReport $verified,
        public array $aiProposals,
        public bool $aiTruncated,
        public \DateTimeImmutable $dateFrom,
        public \DateTimeImmutable $dateTo,
    ) {
    }

    /** Текст статуса поиска фразы в списке поисков. */
    public function searchStatus(CashRulePhraseTarget $search): string
    {
        if (null !== $search->candidateKey && isset($this->dismissed[$search->candidateKey])) {
            return 'Отклонено';
        }

        return match ($search->status) {
            'ready' => 'Проверить «'.$search->phrase.'»',
            'pending' => 'В очереди',
            'sending' => 'Отправляется',
            'retryable' => 'Не отправлено. Повторите поиск с теми же условиями.',
            'delayed' => 'Ответ задерживается. Повторите поиск с теми же условиями.',
            'insufficient' => 'Недостаточно данных',
            default => 'Поиск завершился ошибкой. Можно повторить запрос.',
        };
    }
}
