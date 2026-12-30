<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanSource;
use App\Company\Entity\Counterparty;
use Symfony\Component\Validator\Constraints as Assert;

final class PaymentPlanDTO
{
    #[Assert\NotNull]
    public \DateTimeInterface $plannedAt;

    #[Assert\Positive]
    #[Assert\Regex(pattern: '/^\d{1,12}(?:\.\d{1,2})?$/D', message: 'Укажите сумму с точностью до двух знаков после запятой.')]
    public string $amount;

    #[Assert\NotNull]
    public ?CashflowCategory $cashflowCategory = null;

    public ?MoneyAccount $moneyAccount = null;

    public string $currency = 'RUB';

    public bool $confirmCurrency = false;

    public ?Counterparty $counterparty = null;

    public ?string $comment = null;

    public ?string $status = null;

    public ?\DateTimeInterface $expectedAt = null;

    #[Assert\Range(min: 0, max: 100)]
    public int $probability = 100;

    public bool $isFrozen = false;

    public PaymentPlanSource $source = PaymentPlanSource::MANUAL;

    public ?string $externalId = null;

    /** Ключ повтора формы создания = ID плана (UUIDv7 из скрытого поля). */
    public ?string $idempotencyKey = null;

    public function __construct()
    {
        $this->plannedAt = new \DateTimeImmutable();
        $this->expectedAt = $this->plannedAt;
        $this->amount = '0';
    }
}
