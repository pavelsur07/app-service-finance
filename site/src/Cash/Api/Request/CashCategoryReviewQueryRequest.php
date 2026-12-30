<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Что показать на проверке статей; недоступный месяц — последний завершённый. */
final readonly class CashCategoryReviewQueryRequest
{
    /** Показать и решённые; по умолчанию — только нерешённые. */
    public const SHOW_ALL = 'all';

    public function __construct(
        public ?string $month = null,
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
        public ?string $show = null,
        /** Только эта операция — перечитать строку после отказа. */
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(CashCategoryReviewVerdictRequest::UUID)]
        public ?string $operation = null,
    ) {
    }
}
