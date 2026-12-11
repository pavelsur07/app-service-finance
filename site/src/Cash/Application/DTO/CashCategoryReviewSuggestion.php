<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

/**
 * Статья, которую можно поставить одним нажатием: предложил ИИ, обычная у контрагента или и то и другое.
 */
final readonly class CashCategoryReviewSuggestion
{
    public function __construct(
        public string $categoryId,
        public string $categoryName,
        public bool $fromAi,
        public bool $usual,
        public ?int $confidencePercent = null,
    ) {
    }

    public function label(): string
    {
        return implode(' · ', array_filter([
            $this->fromAi ? 'ИИ'.(null === $this->confidencePercent ? '' : ' '.$this->confidencePercent.'%') : null,
            $this->usual ? 'обычно' : null,
        ]));
    }
}
