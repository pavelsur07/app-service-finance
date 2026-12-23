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
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Domain\ValueObject\Money;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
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
        private AuditContextProvider $auditContextProvider,
    ) {
    }

    /**
     * @param bool $skipLockedPlans кандидат, заблокированный другой транзакцией, пропускается без
     *                              ожидания — для вызывающего, который уже держит блокировку другого плана
     */
    public function matchForTransaction(CashTransaction $transaction, bool $skipLockedPlans = false): ?PaymentPlan
    {
        $existingMatch = $this->paymentPlanMatchRepository->findOneByTransactionAndCompanyId(
            $transaction,
            (string) $transaction->getCompany()->getId(),
        );
        if (null !== $existingMatch) {
            return $existingMatch->getPlan();
        }

        $currency = $transaction->getCurrency();
        if (null === FiatCurrency::tryFrom($currency)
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
        // последнем знаке. Валюта плана должна совпасть с валютой факта (курсы не
        // пересчитываются) и проверяется повторно под блокировкой.
        $txAmount = Money::fromString($transaction->getAmount(), $currency)->amountMinor();
        if ($txAmount <= 0) {
            return null;
        }

        $txCategory = $transaction->getSingleSplitCategory();
        $txCounterparty = $transaction->getCounterparty();

        $ranked = [];

        foreach ($candidates as $plan) {
            $amountDiff = $this->eligibleAmountDifference($plan, $currency, $txAmount);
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
                if (!$this->paymentPlanRepository->lockIfAvailableForMatch((string) $plan->getId(), (string) $company->getId(), $skipLockedPlans)) {
                    continue;
                }

                $this->em->refresh($plan);
                $planDate = $plan->getPlannedAt()?->format('Y-m-d');
                $planAccountId = $plan->getMoneyAccount()?->getId();
                if ($plan->hasRejected((string) $transaction->getId()) || $plan->getType() !== $type || (null !== $planAccountId && $accountId !== $planAccountId)
                    || $planDate !== $candidate['date']
                    || $plan->getCashflowCategory()->getId() !== $candidate['categoryId']
                    || $plan->getCounterparty()?->getId() !== $candidate['counterpartyId']
                    || $this->eligibleAmountDifference($plan, $currency, $txAmount) !== $candidate['amountDiff']) {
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

        $this->link($bestPlan, $transaction, false);

        return $bestPlan;
    }

    /** Вызывающий проверил пару под блокировкой и отвечает за flush. */
    public function link(PaymentPlan $bestPlan, CashTransaction $transaction, bool $confirmed): void
    {
        $company = $bestPlan->getCompany();
        if (!$this->em->getConnection()->isTransactionActive() || $company->getId() !== $transaction->getCompany()->getId() || $bestPlan->hasRejected((string) $transaction->getId())) {
            throw new \LogicException('Invalid payment plan match.');
        }
        $match = new PaymentPlanMatch(
            Uuid::uuid4()->toString(),
            $company,
            $bestPlan,
            $transaction,
            new \DateTimeImmutable(),
            $confirmed,
        );

        // Без flush(): совпадение и статус плана сохраняет вызывающий Action.
        $this->em->persist($match);
        $this->paymentPlanService->transitionStatus($bestPlan, PaymentPlanStatusEnum::PAID->value);
    }

    /**
     * Снимает связь, переставшую подходить после правки операции, по тем же правилам, что и
     * сопоставление: направление, счёт, дата ±1 день, валюта, сумма в пределах 5%, одна статья.
     * План берётся под FOR UPDATE (порядок: операция и счёт раньше плана, как при создании).
     * Требует активной транзакции вызывающего, сам не коммитит; true — связь снята, и перед
     * новым сопоставлением вызывающий делает flush(): кандидаты читаются из БД.
     */
    public function releaseIfStale(CashTransaction $transaction): bool
    {
        $match = $this->paymentPlanMatchRepository->findOneByTransactionAndCompanyId(
            $transaction,
            (string) $transaction->getCompany()->getId(),
        );
        if (null === $match) {
            return false;
        }

        $plan = $this->lockPlan($match->getPlan());
        if ($this->stillFits($plan, $transaction, $match->isConfirmed() ? 7 : 1)) {
            return false;
        }

        $this->releaseLocked($match, $plan);

        return true;
    }

    /**
     * Снимает связь безусловно (правка разбивки решает сама, что связь ложная): удаляет
     * сопоставление, оплаченный план возвращает в «Запланировано» — он снова ждёт оплату.
     * Требует активной транзакции вызывающего, сам не коммитит.
     */
    public function release(PaymentPlanMatch $match): void
    {
        $plan = $this->lockPlan($match->getPlan());
        $plan->rejectTransaction((string) $match->getTransaction()->getId());
        $this->releaseLocked($match, $plan);
    }

    /**
     * Снимает связи удаляемых операций: оплата держалась на удалённом факте, план возвращается
     * в «Запланировано». Планы блокируются по возрастанию UUID — в том же порядке, что календарь
     * (`ChangeTimelineAction`), иначе пакет из нескольких планов дал бы с ним дедлок.
     * Требует активной транзакции вызывающего, сам не коммитит; возвращает число снятых связей.
     *
     * @param list<CashTransaction> $transactions
     */
    public function releaseForTransactions(string $companyId, array $transactions): int
    {
        $matches = $this->paymentPlanMatchRepository->findByTransactionIdsAndCompanyId(
            array_map(static fn (CashTransaction $transaction): string => (string) $transaction->getId(), $transactions),
            $companyId,
        );
        usort($matches, static fn (PaymentPlanMatch $a, PaymentPlanMatch $b): int => strcmp(
            (string) $a->getPlan()->getId(),
            (string) $b->getPlan()->getId(),
        ));
        foreach ($matches as $match) {
            $this->releaseLocked($match, $this->lockPlan($match->getPlan()));
        }

        return \count($matches);
    }

    private function lockPlan(PaymentPlan $plan): PaymentPlan
    {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('Payment plan match release requires an active transaction.');
        }
        $this->em->refresh($plan, LockMode::PESSIMISTIC_WRITE);

        return $plan;
    }

    private function releaseLocked(PaymentPlanMatch $match, PaymentPlan $plan): void
    {
        $transaction = $match->getTransaction();
        $diff = ['paymentPlanMatch' => ['before' => (string) $plan->getId(), 'after' => null]];
        $this->em->remove($match);

        // Переход из PAID общими правилами запрещён (оплата — конечный статус); здесь оплату
        // отменяет само снятие факта, поэтому статус возвращается напрямую.
        if (PaymentPlanStatusEnum::PAID === $plan->getStatus()) {
            $plan->setStatus(PaymentPlanStatusEnum::PLANNED);
            $diff['paymentPlanStatus'] = [PaymentPlanStatusEnum::PAID->value, PaymentPlanStatusEnum::PLANNED->value];
        }

        $this->em->persist(new AuditLog(
            (string) $transaction->getCompany()->getId(),
            CashTransaction::class,
            (string) $transaction->getId(),
            AuditLogAction::UPDATE,
            $diff,
            $this->resolveActorUserId(),
        ));
    }

    private function stillFits(PaymentPlan $plan, CashTransaction $transaction, int $days): bool
    {
        $currency = $transaction->getCurrency();
        if (null === FiatCurrency::tryFrom($currency)
            || $transaction->isTransfer() || $transaction->isDeleted() || $transaction->getSplits()->count() > 1) {
            return false;
        }

        $planDate = $plan->getPlannedAt();
        $planAccountId = $plan->getMoneyAccount()?->getId();
        if (null === $planDate
            || $plan->getType() !== PaymentPlanType::from($transaction->getDirection()->value)
            || (null !== $planAccountId && $planAccountId !== $transaction->getMoneyAccount()->getId())
            || (int) $planDate->setTime(0, 0)->diff($transaction->getOccurredAt()->setTime(0, 0))->format('%a') > $days) {
            return false;
        }

        $txAmount = Money::fromString($transaction->getAmount(), $currency)->amountMinor();

        return $txAmount > 0 && null !== $this->eligibleAmountDifference($plan, $currency, $txAmount);
    }

    private function resolveActorUserId(): ?string
    {
        try {
            return $this->auditContextProvider->getActorUserId();
        } catch (\Throwable) {
            return null;
        }
    }

    private function eligibleAmountDifference(PaymentPlan $plan, string $currency, int $transactionAmount): ?int
    {
        if ($currency !== $plan->getCurrency()) {
            return null;
        }
        $planAmount = Money::fromString($plan->getAmount(), $currency)->amountMinor();
        if ($planAmount <= 0) {
            return null;
        }

        $difference = abs($planAmount - $transactionAmount);

        return $difference <= intdiv($planAmount, 20) ? $difference : null;
    }
}
