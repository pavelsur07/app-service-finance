<?php

declare(strict_types=1);

namespace App\OneC\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Фильтры и страница счетов; имена — как в адресе страницы «Документы 1С». */
final readonly class InvoiceListRequest
{
    public function __construct(
        #[Assert\Choice(['not_paid', 'partially_paid', 'paid', ''])]
        public string $status = '',
        /** `1` — вместе с отменёнными. */
        public string $cancelled = '',
        #[Assert\Range(min: 1, max: 1000000)]
        public int $page = 1,
    ) {
    }
}
