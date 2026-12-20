<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

use App\Cash\Application\DTO\PaymentPlanDTO;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus as PaymentPlanStatusEnum;
use App\Cash\Enum\PaymentPlan\PaymentPlanType as PaymentPlanTypeEnum;
use App\Company\Entity\Company;
use App\Shared\Domain\ValueObject\Money;
use Webmozart\Assert\Assert;

/**
 * Переносит данные формы планового платежа в сущность. Без flush():
 * сохраняют CreatePaymentPlanAction и UpdatePaymentPlanAction.
 */
final readonly class PaymentPlanDtoApplier
{
    public function __construct(private PaymentPlanService $paymentPlanService)
    {
    }

    public function apply(PaymentPlan $plan, Company $company, PaymentPlanDTO $dto, bool $isNew = false): void
    {
        // Форма требует статью; контроллер вызывает Action только при её наличии.
        $category = $dto->cashflowCategory;
        Assert::notNull($category, 'Статья ДДС планового платежа обязательна.');

        $this->paymentPlanService->applyCompanyScope($plan, $company);
        if (1 !== preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $dto->amount)) {
            throw new \DomainException('Укажите сумму с точностью до двух знаков после запятой.');
        }
        $currency = $dto->moneyAccount?->getCurrency() ?? $dto->currency;
        if (null === $dto->moneyAccount && null === \App\Cash\Enum\FiatCurrency::tryFrom($currency)) {
            throw new \DomainException('Для этой валюты выберите кошелёк.');
        }
        if (!$isNew && $currency !== $plan->getCurrency() && (!$dto->confirmCurrency || PaymentPlanStatusEnum::PAID === $plan->getStatus())) {
            throw new \DomainException('Подтвердите сумму в новой валюте в календаре.');
        }
        if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new \DomainException('Проверьте код валюты счёта.');
        }
        $amount = Money::fromString($dto->amount, $currency);
        if (!$amount->isPositive()) {
            throw new \DomainException('Укажите положительную сумму.');
        }
        if ($isNew) {
            $plan->setStatus($this->resolveStatus($dto->status));
        } elseif (null !== $dto->status && '' !== $dto->status) {
            $this->paymentPlanService->transitionStatus($plan, $dto->status);
        }
        $plan->setCashflowCategory($category);
        $plan->setPlannedAt(\DateTimeImmutable::createFromInterface($dto->plannedAt));
        $expectedAt = $dto->expectedAt ?? $dto->plannedAt;
        $plan->setExpectedAt(\DateTimeImmutable::createFromInterface($expectedAt));
        $plan->setAmount($amount->toDecimalString());
        $plan->setMoneyAccount($dto->moneyAccount)->setUnassignedCurrency($currency);
        $plan->setCounterparty($dto->counterparty);
        $plan->setComment($dto->comment);
        $plan->setProbability($dto->probability);
        $plan->setIsFrozen($dto->isFrozen);

        $resolvedType = $this->paymentPlanService->resolveTypeByCategory($category);
        $plan->setType(PaymentPlanTypeEnum::from($resolvedType));
    }

    private function resolveStatus(?string $status): PaymentPlanStatusEnum
    {
        if (null === $status || '' === $status) {
            return PaymentPlanStatusEnum::PLANNED;
        }

        return PaymentPlanStatusEnum::from($status);
    }
}
