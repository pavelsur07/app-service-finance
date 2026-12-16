<?php

declare(strict_types=1);

namespace App\Finance\Exception;

/**
 * Валютный документ нельзя учесть в рублях: на дату оплаты нет курса ЦБ РФ.
 * Учесть сумму один к одному или по более позднему курсу нельзя.
 */
final class DocumentFxRateMissingException extends \DomainException
{
    public function __construct(string $currency, \DateTimeImmutable $paidOn)
    {
        parent::__construct(sprintf('Нет курса ЦБ РФ для %s на %s: документ ОПиУ нельзя пересчитать в рубли.', $currency, $paidOn->format('d.m.Y')));
    }
}
