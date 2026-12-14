<?php

declare(strict_types=1);

namespace App\Report\Cashflow;

use App\Cash\Application\DTO\FxRateTable;
use App\Cash\Application\DTO\RubValuedTransferLeg;
use App\Cash\Enum\FiatCurrency;
use App\Report\Exception\FxRateMissingException;
use App\Shared\Domain\ValueObject\Money;

/**
 * Пересчёт сумм отчёта ДДС в рубли. Правила утверждены Владельцем и записаны в
 * `docs/tasks/cashflow-report-rub/plan.md`; менять их молча нельзя.
 *
 * Сумма × официальный курс ЦБ РФ, действующий на дату, с округлением до копейки half-up.
 * Нога кросс-валютного перевода оценивается рублёвой суммой парной ноги: пара даёт ноль,
 * а отличие курса сделки от курса ЦБ попадает в курсовую разницу. Курса нет — исключение:
 * подставлять единицу, ноль или более поздний курс нельзя.
 */
final readonly class CashflowRubValuation
{
    /** @var array<string, RubValuedTransferLeg> по id операции */
    private array $transferLegs;

    /**
     * @param list<RubValuedTransferLeg> $transferLegs
     */
    public function __construct(private FxRateTable $rates, array $transferLegs)
    {
        $this->transferLegs = array_column($transferLegs, null, 'transactionId');
    }

    /**
     * Рублёвая сумма строки разбивки операции, без знака.
     *
     * Строка разбивки ноги перевода берёт свою долю рублёвой суммы парной ноги; у ноги из
     * нескольких строк доли округляются по отдельности и в сумме могут разойтись на копейки.
     */
    public function flow(string $transactionId, string $amount, string $currency, \DateTimeImmutable $occurredAt): string
    {
        $leg = $this->transferLegs[$transactionId] ?? null;
        if (null === $leg) {
            return $this->onDate($amount, $currency, $occurredAt);
        }

        return Money::fromString($leg->rubAmount, FiatCurrency::RUB->value)->multiplyByRatio($amount, $leg->amount)->toDecimalString();
    }

    /**
     * Сумма в рублях по курсу, действующему на дату. Нулевой сумме курс не нужен.
     *
     * @throws FxRateMissingException
     */
    public function onDate(string $amount, string $currency, \DateTimeImmutable $date): string
    {
        if (0 === bccomp($amount, '0', 12)) {
            return '0.00';
        }

        return Money::fromString(bcmul($amount, $this->rate($currency, $date), 12), FiatCurrency::RUB->value)->toDecimalString();
    }

    /**
     * Рублей за единицу валюты на дату, без хвостовых нулей: «85», «82.7937», «0.177505».
     *
     * @throws FxRateMissingException
     */
    public function rate(string $currency, \DateTimeImmutable $date): string
    {
        $rate = $this->rates->rateOn($currency, $date) ?? throw new FxRateMissingException($currency, $date);

        return str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate;
    }

    /** День (`Y-m-d`), которым ЦБ установил курс, действующий на дату; у рубля — `null`. */
    public function rateDate(string $currency, \DateTimeImmutable $date): ?string
    {
        return $this->rates->rateDateOn($currency, $date);
    }
}
