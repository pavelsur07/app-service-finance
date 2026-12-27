<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Вид очереди разнесения; фильтры — CashTransactionListRequest того же адреса. */
final readonly class CashAssignmentQueueRequest
{
    public function __construct(
        #[Assert\Choice(['open', 'suggested', 'choice', 'unavailable'])]
        public string $tab = 'open',
        #[Assert\Choice(['groups', 'rows'])]
        public string $view = 'groups',
        /** Ключ подгруппы: только её строки. */
        #[Assert\Regex('/^[0-9a-f]{40}$/')]
        public ?string $group = null,
    ) {
    }
}
