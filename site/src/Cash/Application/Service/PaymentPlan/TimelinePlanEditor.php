<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

use App\Cash\Application\DTO\PaymentPlanDTO;
use App\Cash\Domain\Identifier\CanonicalUuid;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\PaymentPlan\PaymentRecurrenceRule;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Company\Facade\CounterpartyFacade;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class TimelinePlanEditor
{
    public function __construct(
        private MoneyAccountRepository $accounts,
        private CounterpartyFacade $parties,
        private CashflowCategoryRepository $categories,
        private PaymentPlanDtoApplier $applier,
        private PaymentRecurrenceService $recurrences,
    ) {
    }

    public static function date(mixed $value): \DateTimeImmutable
    {
        $date = is_string($value) && preg_match('/^[1-9]\d{3}-\d\d-\d\d$/D', $value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new \DomainException('Укажите корректную дату.');
        }

        return $date;
    }

    public static function id(mixed $value): string
    {
        if (!is_string($value) || !CanonicalUuid::isValid($value)) {
            throw new NotFoundHttpException('Запись недоступна.');
        }

        return strtolower($value);
    }

    /** @param array<string,mixed> $input
     * @return list<string>
     */
    public static function ids(array $input): array
    {
        $ids = $input['ids'] ?? [];
        if (!is_array($ids) || !$ids || !array_is_list($ids)) {
            throw new \DomainException('Выберите операции.');
        }
        $ids = array_unique(array_map(self::id(...), $ids));
        sort($ids);

        return $ids;
    }

    public static function validateMove(bool $locked, \DateTimeImmutable $date, \DateTimeImmutable $today): void
    {
        if ($locked || $date < $today) {
            throw new \DomainException('Перенос недоступен. Проверьте дату, статус и фиксацию срока.');
        }
    }

    /** @param array<string,mixed> $input */
    public function apply(Company $company, array $input, ?PaymentPlan $plan, \DateTimeImmutable $today, bool $restore = false): PaymentPlan
    {
        $companyId = (string) $company->getId();
        $date = self::date($input['date'] ?? null);
        $new = null === $plan;
        if (!$restore && $date != $plan?->getPlannedAt()) {
            self::validateMove($plan?->isFrozen() ?? false, $date, $today);
        }
        $dto = new PaymentPlanDTO();
        $dto->cashflowCategory = $this->categories->findOneByIdAndCompanyId(self::id($input['category'] ?? null), $companyId) ?? throw new NotFoundHttpException();
        if (isset($input['account'])) {
            $dto->moneyAccount = $this->accounts->findOneByIdAndCompanyId(self::id($input['account']), $companyId) ?? throw new NotFoundHttpException();
        }
        $currency = $input['currency'] ?? $dto->moneyAccount?->getCurrency() ?? ($restore ? 'RUB' : ($plan?->getCurrency() ?? 'RUB'));
        if (!is_string($currency) || (null !== $dto->moneyAccount && $dto->moneyAccount->getCurrency() !== $currency)) {
            throw new \DomainException('Валюта должна совпадать с валютой счёта.');
        }
        $dto->currency = $currency;
        $dto->confirmCurrency = $restore || true === ($input['confirmCurrency'] ?? false);
        if (isset($input['counterparty'])) {
            $dto->counterparty = $this->parties->findEntityByIdAndCompany(self::id($input['counterparty']), $companyId) ?? throw new NotFoundHttpException();
        }
        if (!is_string($input['amount'] ?? null) || (isset($input['comment']) && !is_string($input['comment'])) || !is_bool($input['frozen'] ?? false)) {
            throw new \DomainException('Проверьте сумму и поля операции.');
        }
        $dto->amount = $input['amount'];
        $dto->plannedAt = $dto->expectedAt = $date;
        $dto->comment = $input['comment'] ?? null;
        $dto->isFrozen = $input['frozen'] ?? $plan?->isFrozen() ?? false;
        $dto->probability = $plan?->getProbability() ?? 100;
        $plan ??= new PaymentPlan(self::id($input['key'] ?? null), $company, $dto->cashflowCategory, $date, $dto->amount);
        $this->applier->apply($plan, $company, $dto, $new);
        if ($restore) {
            $plan->setType(PaymentPlanType::from($input['type']))->setStatus(PaymentPlanStatus::from($input['status']));
        } elseif ($plan->getType()->value !== ($input['type'] ?? null) || PaymentPlanType::TRANSFER === $plan->getType()) {
            throw new \DomainException('Выберите статью соответствующего типа.');
        }

        return $plan;
    }

    /** @param array<string,mixed> $input
     * @return list<PaymentPlan>
     */
    public function createSeries(Company $company, array $input, \DateTimeImmutable $today): array
    {
        $seed = $this->apply($company, $input, null, $today);

        return $this->expand($seed, $input);
    }

    /** @param array<string,mixed> $input
     * @return list<PaymentPlan>
     */
    public function expand(PaymentPlan $seed, array $input): array
    {
        $company = $seed->getCompany();
        $plans = [$seed];
        if (!isset($input['repeat'])) {
            return $plans;
        }
        $start = self::date($input['date']);
        $until = self::date($input['until'] ?? null);
        if (!in_array($input['repeat'], ['WEEKLY', 'MONTHLY'], true) || $until <= $start || $until > $start->modify('+2 years')) {
            throw new \DomainException('Выберите повтор в пределах двух лет.');
        }
        $rule = new PaymentRecurrenceRule(Uuid::uuid7()->toString(), $company, $input['repeat']);
        $rule->setUntil($until);
        $seed->setRecurrenceRule($rule);
        foreach ($this->recurrences->expandOccurrences($seed, $start, $until) as $copy) {
            $date = $copy->getPlannedAt();
            \assert(null !== $date);
            $item = new PaymentPlan(Uuid::uuid7()->toString(), $company, $seed->getCashflowCategory(), $date, $seed->getAmount());
            $item->setMoneyAccount($seed->getMoneyAccount())->setUnassignedCurrency($seed->getCurrency())->setCounterparty($seed->getCounterparty())
                ->setComment($seed->getComment())->setIsFrozen($seed->isFrozen())->setType($seed->getType())
                ->setStatus($seed->getStatus())->setRecurrenceRule($rule);
            $plans[] = $item;
        }

        return $plans;
    }
}
