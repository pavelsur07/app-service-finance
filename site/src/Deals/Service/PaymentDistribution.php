<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Deals\Exception\ValidationFailed;
use App\Shared\Domain\ValueObject\Money;
use Ramsey\Uuid\Uuid;

final readonly class PaymentDistribution
{
    /** @var array<string,string> */
    public array $sales;
    /** @var array<string,string> */
    public array $advances;
    public Money $total;

    /**
     * @param array<string,string> $sales
     * @param array<string,string> $advances
     */
    public function __construct(array $sales, array $advances)
    {
        if ([] === $sales && [] === $advances) {
            throw new ValidationFailed('Укажите сумму хотя бы по одному акту или авансу.');
        }
        $this->sales = self::amounts($sales);
        $this->advances = self::amounts($advances);
        $total = Money::fromMinor(0, 'RUB');
        foreach ([$this->sales, $this->advances] as $rows) {
            foreach ($rows as $amount) {
                $total = $total->add(Money::fromString($amount, 'RUB'));
                if ($total->amountMinor() > 999999999999999999) {
                    throw new ValidationFailed('Слишком большая сумма распределения.');
                }
            }
        }
        $this->total = $total;
    }

    /**
     * @param array<array-key,mixed> $rows
     *
     * @return array<string,string>
     */
    private static function amounts(array $rows): array
    {
        $result = [];
        foreach ($rows as $id => $amount) {
            $id = strtolower((string) $id);
            if (!Uuid::isValid($id) || isset($result[$id]) || !is_string($amount) || !preg_match('/^[0-9]{1,16}(?:\.[0-9]{1,2})?$/D', $amount) || bccomp($amount, '0', 2) <= 0) {
                throw new ValidationFailed('Проверьте назначение и положительную сумму в рублях с точностью до копейки.');
            }
            $result[$id] = bcadd($amount, '0', 2);
        }
        ksort($result);

        return $result;
    }
}
