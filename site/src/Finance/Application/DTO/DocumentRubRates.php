<?php

declare(strict_types=1);

namespace App\Finance\Application\DTO;

use App\Cash\Application\DTO\FxRateTable;
use App\Cash\Enum\FiatCurrency;
use App\Finance\Entity\Document;
use App\Finance\Exception\DocumentFxRateMissingException;
use App\Shared\Domain\ValueObject\Money;

/**
 * Рублёвая оценка сумм документов ОПиУ. Правило утверждено Владельцем 16.12.2026
 * (docs/tasks/pl-foreign-currency/plan.md): сумма операции × курс ЦБ РФ, действующий на дату
 * оплаты (операции ДДС), с округлением до копейки; дата самого документа на курс не влияет.
 * Документ без основания ДДС — в рублях. `null` — курса на дату оплаты нет.
 */
final readonly class DocumentRubRates
{
    public function __construct(private FxRateTable $rates)
    {
    }

    public static function currencyOf(Document $document): string
    {
        return $document->getCashTransaction()?->getCurrency() ?? FiatCurrency::RUB->value;
    }

    public static function isForeign(Document $document): bool
    {
        return FiatCurrency::RUB->value !== self::currencyOf($document);
    }

    public function toRub(Document $document, string $amount): ?string
    {
        $transaction = $document->getCashTransaction();

        return null === $transaction
            ? bcadd($amount, '0', 2)
            : $this->convert($transaction->getCurrency(), $transaction->getOccurredAt(), $amount);
    }

    /**
     * @throws DocumentFxRateMissingException
     */
    public function toRubOrFail(Document $document, string $amount): string
    {
        return $this->toRub($document, $amount)
            ?? throw new DocumentFxRateMissingException(self::currencyOf($document), $document->getCashTransaction()?->getOccurredAt() ?? $document->getDate());
    }

    public function convert(string $currency, \DateTimeImmutable $paidOn, string $amount): ?string
    {
        if (FiatCurrency::RUB->value === $currency) {
            return bcadd($amount, '0', 2);
        }
        $rate = $this->rates->rateOn($currency, $paidOn);

        return null === $rate ? null : Money::fromString(bcmul($amount, $rate, 12), FiatCurrency::RUB->value)->toDecimalString();
    }

    /** Рублей за единицу валюты документа на дату оплаты. */
    public function rateFor(Document $document): ?string
    {
        $transaction = $document->getCashTransaction();

        return null === $transaction ? '1' : $this->rates->rateOn($transaction->getCurrency(), $transaction->getOccurredAt());
    }

    /** День (`Y-m-d`), которым ЦБ установил этот курс: в выходные действует прежний. */
    public function rateDateFor(Document $document): ?string
    {
        $transaction = $document->getCashTransaction();

        return null === $transaction ? null : $this->rates->rateDateOn($transaction->getCurrency(), $transaction->getOccurredAt());
    }
}
