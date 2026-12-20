<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Application\Service\PaymentPlan\PaymentRecurrenceService;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus as PaymentPlanStatusEnum;
use App\Cash\Enum\PaymentPlan\PaymentPlanType as PaymentPlanTypeEnum;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Cash\Repository\PaymentPlan\PaymentRecurrenceRuleRepository;
use App\Company\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Создаёт плановые платежи повторяющихся правил на период календаря. Вызывается
 * при открытии календаря; ключ экземпляра — правило и исходная дата.
 */
final class MaterializeRecurringPaymentPlansAction
{
    public function __construct(
        private readonly PaymentRecurrenceRuleRepository $recurrenceRuleRepository,
        private readonly PaymentPlanRepository $paymentPlanRepository,
        private readonly PaymentRecurrenceService $paymentRecurrenceService,
        private readonly PaymentPlanService $paymentPlanService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(Company $company, \DateTimeInterface $from, \DateTimeInterface $to): int
    {
        $rangeStart = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0);
        $rangeEnd = \DateTimeImmutable::createFromInterface($to)->setTime(0, 0);

        if ($rangeEnd < $rangeStart) {
            return 0;
        }

        $rules = $this->recurrenceRuleRepository->findActiveByCompany($company);
        if ([] === $rules) {
            return 0;
        }

        return $this->entityManager->wrapInTransaction(function () use ($company, $rangeStart, $rangeEnd, $rules): int {
            $this->entityManager->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['recurrence:'.$company->getId()]);
            $created = 0;
            foreach ($this->missing($company, $rangeStart, $rangeEnd, $rules) as $plan) {
                $this->entityManager->persist($plan);
                ++$created;
            }

            return $created;
        });
    }

    /**
     * @param list<\App\Cash\Entity\PaymentPlan\PaymentRecurrenceRule>|null $rules
     *
     * @return \Generator<int, PaymentPlan>
     */
    public function missing(Company $company, \DateTimeImmutable $rangeStart, \DateTimeImmutable $rangeEnd, ?array $rules = null): \Generator
    {
        $rules ??= $this->recurrenceRuleRepository->findActiveByCompany($company);
        if (!$rules) {
            return;
        }
        $existing = $seeds = [];
        foreach ($this->paymentPlanRepository->recurringPlans((string) $company->getId()) as $item) {
            $id = $item->getRecurrenceRule()?->getId();
            $seeds[$id] ??= $item;
            $existing[$id][($item->getOriginalDate() ?? $item->getDocumentDate())->format('Y-m-d')] = true;
        }

        foreach ($rules as $rule) {
            $seed = $seeds[$rule->getId()] ?? null;
            if (!$seed) {
                continue;
            }

            $occurrences = $this->paymentRecurrenceService->expandOccurrences($seed, $rangeStart, $rangeEnd);

            foreach ($occurrences as $occurrence) {
                $plannedAt = \DateTimeImmutable::createFromInterface($occurrence->getPlannedAt())->setTime(0, 0);
                $amount = (string) $occurrence->getAmount();
                $category = $occurrence->getCashflowCategory();

                if (isset($existing[$rule->getId()][$plannedAt->format('Y-m-d')])) {
                    continue;
                }

                $plan = new PaymentPlan(
                    Uuid::uuid4()->toString(),
                    $company,
                    $category,
                    $plannedAt,
                    $amount
                );

                $plan->setMoneyAccount($occurrence->getMoneyAccount())->setUnassignedCurrency($occurrence->getCurrency());
                $plan->setCounterparty($occurrence->getCounterparty());
                $plan->setIsFrozen($occurrence->isFrozen());
                $plan->setComment($occurrence->getComment());
                $plan->setRecurrenceRule($rule);
                $plan->setPlannedAt($plannedAt);
                $plan->setAmount($amount);

                $resolvedType = $this->paymentPlanService->resolveTypeByCategory($category);
                $plan->setType(PaymentPlanTypeEnum::from($resolvedType));
                $plan->setStatus(PaymentPlanStatusEnum::PLANNED);

                yield $plan;
            }
        }
    }
}
