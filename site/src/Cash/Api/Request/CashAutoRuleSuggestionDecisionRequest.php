<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CashAutoRuleSuggestionDecisionRequest
{
    public function __construct(
        #[Assert\Positive]
        public int $revision,
        #[Assert\NotBlank]
        #[Assert\Regex('/^[a-f0-9]{64}$/D')]
        public string $confirmation,
        public bool $accept,
    ) {
    }
}
