<?php

declare(strict_types=1);

namespace App\Deals\Service\Request;

final class AddDealChargeRequest
{
    public function __construct(
        public readonly \DateTimeImmutable $recognizedAt,
        public readonly string $amount,
        public readonly string $chargeTypeId,
        public readonly ?string $comment = null,
        /** UUID записи от формы: повтор с ним возвращает уже созданное. */
        public readonly ?string $id = null,
        public readonly ?string $inputVat = null,
        public readonly ?string $deductibleVat = null,
    ) {
    }
}
