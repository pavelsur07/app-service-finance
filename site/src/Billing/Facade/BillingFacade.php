<?php

declare(strict_types=1);

namespace App\Billing\Facade;

use App\Billing\Domain\PaidPeriodCalculator;
use App\Billing\Domain\SubscriptionAccessPolicy;
use App\Billing\Entity\CompanySubscription;
use App\Billing\Enum\AccessStatus;
use App\Billing\Enum\TariffFeature;
use App\Billing\Facade\DTO\BillingAccessDTO;
use App\Billing\Repository\CompanySubscriptionRepository;

final class BillingFacade implements BillingFacadeInterface
{
    public function __construct(
        private readonly CompanySubscriptionRepository $subscriptions,
        private readonly SubscriptionAccessPolicy $policy,
    ) {
    }

    public function accessFor(string $companyId, \DateTimeImmutable $now): BillingAccessDTO
    {
        return $this->toDto($this->subscriptions->findOneByCompanyId($companyId), $now);
    }

    public function accessForCompanies(array $companyIds, \DateTimeImmutable $now): array
    {
        $subscriptions = $this->subscriptions->findByCompanyIds($companyIds);

        $result = [];
        foreach ($companyIds as $companyId) {
            $result[$companyId] = $this->toDto($subscriptions[$companyId] ?? null, $now);
        }

        return $result;
    }

    public function hasFeature(string $companyId, TariffFeature $feature, \DateTimeImmutable $now): bool
    {
        $subscription = $this->subscriptions->findOneByCompanyId($companyId);

        return \in_array($this->policy->statusOn($subscription, $now), [AccessStatus::ACTIVE, AccessStatus::GRACE], true)
            && true === $subscription?->tariffOn(PaidPeriodCalculator::day($now))->hasFeature($feature);
    }

    private function toDto(?CompanySubscription $subscription, \DateTimeImmutable $now): BillingAccessDTO
    {
        $day = PaidPeriodCalculator::day($now);
        $tariff = $subscription?->tariffOn($day);
        $next = $subscription?->scheduledTariffAfter($day);
        $nextFrom = null !== $subscription && null !== $next ? $subscription->getNextTariffFrom() : null;

        $status = $this->policy->statusOn($subscription, $now);
        $paidUntil = $subscription?->getPaidUntil();

        return new BillingAccessDTO(
            $status,
            $tariff?->getCode(),
            $tariff?->getName(),
            $paidUntil,
            $this->policy->daysLeft($subscription, $now),
            $subscription?->isTrial() ?? false,
            $next?->getName(),
            $nextFrom,
            AccessStatus::GRACE === $status && null !== $paidUntil ? $this->policy->graceUntil($paidUntil) : null,
        );
    }
}
