<?php

declare(strict_types=1);

namespace App\Report\Exception;

/**
 * Для пересчёта в рубли нет курса ЦБ: валюта без курса либо дата раньше первого загруженного.
 */
final class FxRateMissingException extends \DomainException
{
    public function __construct(
        public readonly string $currency,
        public readonly \DateTimeImmutable $date,
    ) {
        parent::__construct(sprintf('Нет курса ЦБ РФ для %s на %s.', $currency, $date->format('d.m.Y')));
    }
}
