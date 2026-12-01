<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class UpdateCashTransferResult
{
    /**
     * @param bool $changed false — перевод уже был в запрошенном состоянии (повтор той же правки)
     */
    public function __construct(
        public string $transferId,
        public bool $changed,
    ) {
    }
}
