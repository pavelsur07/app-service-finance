<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/** Отбор журнала импортов; пустая строка в адресе — без отбора. */
final readonly class CashImportLogListRequest
{
    private const string DATE = '/^\d{4}-\d{2}-\d{2}$/D';

    public function __construct(
        #[Assert\Length(max: 64)]
        public string $source = '',
        #[SerializedName('date_from')]
        #[Assert\Regex(self::DATE, message: 'Укажите существующую дату.')]
        #[Assert\Date(message: 'Укажите существующую дату.')]
        #[Assert\Expression("value === '' or value >= '2000-01-01'", message: 'Укажите дату не раньше 2000 года.')]
        public string $dateFrom = '',
        #[SerializedName('date_to')]
        #[Assert\Regex(self::DATE, message: 'Укажите существующую дату.')]
        #[Assert\Date(message: 'Укажите существующую дату.')]
        #[Assert\Expression("value === '' or this.dateFrom === '' or this.dateFrom <= value", message: 'Начало периода не может быть позже окончания.')]
        #[Assert\Expression("value === '' or value >= '2000-01-01'", message: 'Укажите дату не раньше 2000 года.')]
        public string $dateTo = '',
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
    ) {
    }
}
