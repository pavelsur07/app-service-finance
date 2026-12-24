<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;

final readonly class RefundPlPlan
{
    /** @param list<string> $choices */
    public function __construct(
        public CashTransaction $original,
        public CashTransaction $refund,
        public ?Document $source,
        public ?Document $reversal,
        public ?PLCategory $category,
        public ?string $decision,
        public string $recognition,
        public string $available,
        public array $choices,
        public string $version,
        public bool $differentAnalytics,
    ) {
    }

    public function profitChange(string $choice): string
    {
        $base = !$this->source && in_array($choice, ['reverse', 'keep', 'balance'], true) ? $this->recognition : '0';
        $back = !$this->reversal && 'reverse' === $choice ? $this->refund->getAmount() : '0';

        return CashDirection::OUTFLOW === $this->original->getDirection() ? bcsub($back, $base, 2) : bcsub($base, $back, 2);
    }
}
