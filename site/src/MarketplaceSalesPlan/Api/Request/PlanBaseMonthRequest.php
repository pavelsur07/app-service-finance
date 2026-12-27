<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Request;

use App\MarketplaceSalesPlan\Exception\ActiveCompanyChangedException;
use Symfony\Component\Validator\Constraints as Assert;

/** «По месяцу-основе»: месяц плана и месяц, факт которого подставить (ГГГГ-ММ). */
final readonly class PlanBaseMonthRequest
{
    private const string MONTH = '/^\d{4}-(0[1-9]|1[0-2])$/D';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: self::MONTH, message: 'Месяц — в виде ГГГГ-ММ.')]
        public string $month = '',
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: self::MONTH, message: 'Месяц — в виде ГГГГ-ММ.')]
        public string $base = '',
        /** Компания, для которой открыта страница; пусто — не сверять. */
        #[Assert\Uuid(strict: false)]
        public string $company = '',
    ) {
    }

    /** Активную компанию сменили в другой вкладке — 409, а не «товар не найден». */
    public function assertCompany(string $activeCompanyId): void
    {
        if ('' !== $this->company && $this->company !== $activeCompanyId) {
            throw new ActiveCompanyChangedException();
        }
    }
}
