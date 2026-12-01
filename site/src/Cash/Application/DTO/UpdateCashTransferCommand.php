<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

/**
 * Правка перевода между счетами на месте.
 *
 * expectedVersion — CashTransfer::getVersionToken() на момент открытия формы:
 * защита от потерянной правки при одновременном редактировании.
 */
final readonly class UpdateCashTransferCommand
{
    public function __construct(
        public string $companyId,
        public string $transferId,
        public string $sourceAccountId,
        public string $targetAccountId,
        public string $sourceAmount,
        public string $targetAmount,
        public \DateTimeImmutable $occurredAt,
        public string $expectedVersion,
        public ?string $description = null,
        public ?string $actorUserId = null,
    ) {
    }
}
