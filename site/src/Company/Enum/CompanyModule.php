<?php

declare(strict_types=1);

namespace App\Company\Enum;

enum CompanyModule: string
{
    case MARKETPLACE = 'marketplace';
    case MOYSKLAD = 'moysklad';
    case ONEC = 'onec';
    case DEALS = 'deals';
    case LOANS = 'loans';

    /** @return array<string,string> */
    public static function choices(): array
    {
        return [
            'Маркетплейсы' => self::MARKETPLACE->value,
            'МойСклад' => self::MOYSKLAD->value,
            '1С' => self::ONEC->value,
            'Сделки' => self::DEALS->value,
            'Кредиты' => self::LOANS->value,
        ];
    }
}
