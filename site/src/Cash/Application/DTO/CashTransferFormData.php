<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transfer\CashTransfer;
use Symfony\Component\Validator\Constraints as Assert;

final class CashTransferFormData
{
    #[Assert\NotNull(message: 'Выберите счёт.')]
    public ?MoneyAccount $sourceAccount = null;

    #[Assert\NotNull(message: 'Выберите счёт.')]
    public ?MoneyAccount $targetAccount = null;

    #[Assert\NotBlank(message: 'Введите сумму.')]
    #[Assert\Regex(pattern: '/^\d+(?:[.,]\d{1,2})?$/', message: 'Укажите положительную сумму с точностью не более двух знаков.')]
    public ?string $sourceAmount = null;

    #[Assert\NotBlank(message: 'Введите сумму.')]
    #[Assert\Regex(pattern: '/^\d+(?:[.,]\d{1,2})?$/', message: 'Укажите положительную сумму с точностью не более двух знаков.')]
    public ?string $targetAmount = null;

    #[Assert\NotNull(message: 'Укажите дату.')]
    public ?\DateTimeImmutable $occurredAt;

    #[Assert\Length(max: 1024, maxMessage: 'Не больше {{ limit }} символов.')]
    public ?string $description = null;

    #[Assert\NotBlank(message: 'Нужен ключ повтора.')]
    #[Assert\Length(max: 128)]
    public string $idempotencyKey;

    public function __construct(string $idempotencyKey)
    {
        $this->occurredAt = new \DateTimeImmutable('today');
        $this->idempotencyKey = $idempotencyKey;
    }

    public static function fromTransfer(CashTransfer $transfer): self
    {
        $source = $transfer->getSourceTransaction();
        $target = $transfer->getTargetTransaction();
        $data = new self($transfer->getIdempotencyKey());
        $data->occurredAt = $source->getOccurredAt();
        $data->sourceAccount = $source->getMoneyAccount();
        $data->targetAccount = $target->getMoneyAccount();
        $data->sourceAmount = $source->getAmount();
        $data->targetAmount = $target->getAmount();
        $data->description = $source->getDescription();

        return $data;
    }

    public function normalizedSourceAmount(): string
    {
        return str_replace(',', '.', trim((string) $this->sourceAmount));
    }

    public function normalizedTargetAmount(): string
    {
        return str_replace(',', '.', trim((string) $this->targetAmount));
    }

    public function requiredOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt ?? throw new \LogicException('Transfer date is required after form validation.');
    }
}
