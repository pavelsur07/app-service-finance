<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AiCategorization;

use App\Billing\Enum\TariffFeature;
use App\Billing\Facade\BillingFacadeInterface;
use App\Cash\Repository\Review\CashCategoryAiCheckRepository;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use Psr\Clock\ClockInterface;

/**
 * Можно ли сейчас запросить ИИ-перепроверку статей: функция тарифа, подключение ИИ, лимит расхода, прошлый запрос.
 */
final readonly class CashCategoryAiCheckGate
{
    /** Запрос без ответа дольше суток потерян: его можно повторить. */
    private const WAIT_HOURS = 24;

    public function __construct(
        private BillingFacadeInterface $billing,
        private AiTaskFacadeInterface $ai,
        private CashCategoryAiCheckRepository $checks,
        private ClockInterface $clock,
    ) {
    }

    /** Причина отказа для пользователя; null — можно. */
    public function refusal(string $companyId): ?string
    {
        return match (true) {
            !$this->billing->hasFeature($companyId, TariffFeature::CASH_CATEGORY_AI_CHECK, $this->clock->now()) => 'ИИ-перепроверка не входит в ваш тариф.',
            !$this->ai->isEnabledForCompany($companyId) => 'ИИ для компании не подключён.',
            $this->ai->budgetFor($companyId)->exceeded() => 'Месячный лимит ИИ исчерпан.',
            // Расход виден только с ответом: новый запрос до него обошёл бы лимит.
            $this->isWaiting($companyId) => 'ИИ ещё отвечает на прошлый запрос — обычно в течение часа.',
            default => null,
        };
    }

    /** Есть запрос, на который ИИ ещё может ответить. */
    public function isWaiting(string $companyId): bool
    {
        return $this->checks->hasWaitingSince($companyId, $this->waitingSince());
    }

    public function waitingSince(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(sprintf('-%d hours', self::WAIT_HOURS));
    }
}
