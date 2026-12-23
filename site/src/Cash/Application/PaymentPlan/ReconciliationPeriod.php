<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

final readonly class ReconciliationPeriod
{
    public function __construct(public string $from, public string $to)
    {
        foreach ([$from, $to] as $day) {
            if (!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $day) || !checkdate((int) substr($day, 5, 2), (int) substr($day, 8), (int) substr($day, 0, 4))) {
                throw new \DomainException('Укажите даты в формате ГГГГ-ММ-ДД.');
            }
        }
        if ($from > $to || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days >= 366) {
            throw new \DomainException('Укажите период до 366 дней с датой начала не позднее окончания.');
        }
    }
}
