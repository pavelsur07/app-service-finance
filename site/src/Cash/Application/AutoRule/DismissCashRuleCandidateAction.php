<?php

declare(strict_types=1);

namespace App\Cash\Application\AutoRule;

use App\Cash\Application\DTO\CashAiRuleProposal;
use App\Cash\Application\Service\AutoRule\CashRuleCandidateCatalog;
use App\Cash\Application\Service\AutoRule\CashRuleCandidateDraft;
use App\Cash\Infrastructure\Query\CashRuleCandidateDismissals;

/**
 * Отклонить кандидата правила: строгого, проверенного, предложение ИИ или фразу из поиска `$search`.
 * Повтор по уже отклонённому — без проверок и без изменений (вставка идемпотентна).
 */
final readonly class DismissCashRuleCandidateAction
{
    public function __construct(
        private CashRuleCandidateDraft $candidates,
        private CashRuleCandidateCatalog $catalog,
        private CashRuleCandidateDismissals $dismissals,
    ) {
    }

    /** false — ключ не 64 hex или такого кандидата у компании нет. */
    public function __invoke(string $companyId, string $key, string $search, string $actorUserId): bool
    {
        if (1 !== preg_match('/^[0-9a-f]{64}$/D', $key)) {
            return false;
        }
        $dismissed = $this->dismissals->keys($companyId);
        if (isset($dismissed[$key])) {
            return true;
        }
        $candidate = $this->candidates->find($companyId, '' === $search ? $key : $search);
        if ($candidate?->key() !== $key && !('' === $search && array_any(
            $this->catalog->ai($companyId, $dismissed)[0],
            static fn (CashAiRuleProposal $proposal): bool => $proposal->key() === $key,
        ))) {
            return false;
        }
        $this->dismissals->dismiss($companyId, $key, $actorUserId);

        return true;
    }
}
