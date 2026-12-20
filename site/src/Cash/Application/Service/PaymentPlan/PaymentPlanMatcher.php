<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\PaymentPlan\PaymentPlanMatch;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus as PaymentPlanStatusEnum;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Repository\PaymentPlan\PaymentPlanMatchRepository;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final class PaymentPlanMatcher
{
    public function __construct(
        private EntityManagerInterface $em,
        private PaymentPlanRepository $paymentPlanRepository,
        private PaymentPlanMatchRepository $paymentPlanMatchRepository,
        private PaymentPlanService $paymentPlanService,
    ) {
    }

    public function matchForTransaction(CashTransaction $transaction): ?PaymentPlan
    {
        $existingMatch = $this->paymentPlanMatchRepository->findOneByTransactionAndCompanyId(
            $transaction,
            (string) $transaction->getCompany()->getId(),
        );
        if (null !== $existingMatch) {
            return $existingMatch->getPlan();
        }

        if (FiatCurrency::RUB->value !== $transaction->getCurrency()
            || $transaction->isTransfer() || $transaction->isDeleted() || $transaction->getSplits()->count() > 1) {
            return null;
        }

        $company = $transaction->getCompany();
        $txDate = $transaction->getOccurredAt();
        $from = $txDate->sub(new \DateInterval('P1D'));
        $to = $txDate->add(new \DateInterval('P1D'));

        $accountId = (string) $transaction->getMoneyAccount()->getId();
        $type = PaymentPlanType::from($transaction->getDirection()->value);
        $qb = $this->paymentPlanRepository->createQueryBuilder('plan')
            ->leftJoin(PaymentPlanMatch::class, 'match', 'ON', 'match.plan = plan')
            ->where('plan.company = :company')
            ->andWhere('plan.plannedAt BETWEEN :from AND :to')
            ->andWhere('match.id IS NULL')
            ->andWhere('plan.status IN (:eligibleStatuses)')
            ->andWhere('plan.type = :type')
            ->andWhere('(plan.moneyAccount IS NULL OR IDENTITY(plan.moneyAccount) = :accountId)')
            ->setParameter('type', $type->value)
            ->setParameter('accountId', $accountId)
            ->setParameter('company', $company)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->setParameter(
                'eligibleStatuses',
                [PaymentPlanStatusEnum::PLANNED->value, PaymentPlanStatusEnum::APPROVED->value],
                ArrayParameterType::STRING,
            );

        /** @var list<PaymentPlan> $candidates */
        $candidates = $qb->getQuery()->getResult();

        // Целые минорные единицы, не float: и допуск 5%, и выбор кандидата по
        // разнице сумм сравниваются точно — равные разницы не расходятся в
        // последнем знаке. Сверка только для RUB (проверено выше), валюта плана проверяется повторно под блокировкой.
        $txAmount = Money::fromString($transaction->getAmount(), FiatCurrency::RUB->value)->amountMinor();
        if ($txAmount <= 0) {
            return null;
        }

        $txCategory = $transaction->getSingleSplitCategory();
        $txCounterparty = $transaction->getCounterparty();

        $ranked = [];

        foreach ($candidates as $plan) {
            $amountDiff = $this->eligibleAmountDifference($plan, $txAmount);
            if (null === $amountDiff || null === $plan->getPlannedAt()) {
                continue;
            }

            $score = 0;
            if (null !== $txCategory && $plan->getCashflowCategory()?->getId() === $txCategory->getId()) {
                ++$score;
            }
            if (null !== $txCounterparty && $plan->getCounterparty()?->getId() === $txCounterparty->getId()) {
                ++$score;
            }

            $ranked[] = [
                'plan' => $plan,
                'score' => $score,
                'amountDiff' => $amountDiff,
                'dateDiff' => (int) $plan->getPlannedAt()->diff($txDate)->format('%a'),
                'date' => $plan->getPlannedAt()->format('Y-m-d'),
                'categoryId' => $plan->getCashflowCategory()->getId(),
                'counterpartyId' => $plan->getCounterparty()?->getId(),
            ];
        }

        // Лучший — больше совпадений (статья, контрагент), затем меньше разница сумм, затем дат;
        // при равенстве — порядок выборки (usort стабилен).
        usort($ranked, static fn (array $a, array $b): int => [$b['score'], $a['amountDiff'], $a['dateDiff']]
            <=> [$a['score'], $b['amountDiff'], $b['dateDiff']]);

        // Выборка кандидатов — без блокировки: план, который параллельная транзакция уже заняла,
        // под FOR UPDATE оказывается сопоставленным — берётся следующий. Один план — одно
        // сопоставление (уникальный индекс по plan_id — страховка).
        $bestPlan = null;
        $connection = $this->em->getConnection();
        foreach ($ranked as $candidate) {
            // Отпускаем блокировку отвергнутого кандидата до следующего.
            $connection->createSavepoint('cash_plan_candidate');
            try {
                $plan = $candidate['plan'];
                if (!$this->paymentPlanRepository->lockIfAvailableForMatch((string) $plan->getId(), (string) $company->getId())) {
                    continue;
                }

                $this->em->refresh($plan);
                $planDate = $plan->getPlannedAt()?->format('Y-m-d');
                $planAccountId = $plan->getMoneyAccount()?->getId();
                if ($plan->getType() !== $type || (null !== $planAccountId && $accountId !== $planAccountId)
                    || $planDate !== $candidate['date']
                    || $plan->getCashflowCategory()->getId() !== $candidate['categoryId']
                    || $plan->getCounterparty()?->getId() !== $candidate['counterpartyId']
                    || $this->eligibleAmountDifference($plan, $txAmount) !== $candidate['amountDiff']) {
                    continue;
                }

                $bestPlan = $plan;
                break;
            } finally {
                if (null === $bestPlan) {
                    $connection->rollbackSavepoint('cash_plan_candidate');
                }
                $connection->releaseSavepoint('cash_plan_candidate');
            }
        }

        if (null === $bestPlan) {
            return null;
        }

        $match = new PaymentPlanMatch(
            Uuid::uuid4()->toString(),
            $company,
            $bestPlan,
            $transaction,
            new \DateTimeImmutable(),
        );

        // Без flush(): совпадение и статус плана сохраняет вызывающий Action.
        $this->em->persist($match);
        $this->paymentPlanService->transitionStatus($bestPlan, PaymentPlanStatusEnum::PAID->value);

        return $bestPlan;
    }

    private function eligibleAmountDifference(PaymentPlan $plan, int $transactionAmount): ?int
    {
        if (FiatCurrency::RUB->value !== $plan->getCurrency()) {
            return null;
        }
        $planAmount = Money::fromString($plan->getAmount(), FiatCurrency::RUB->value)->amountMinor();
        if ($planAmount <= 0) {
            return null;
        }

        $difference = abs($planAmount - $transactionAmount);

        return $difference <= intdiv($planAmount, 20) ? $difference : null;
    }
}
