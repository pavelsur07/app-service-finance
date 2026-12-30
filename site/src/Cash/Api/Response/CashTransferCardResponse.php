<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Http\CashTransferPage;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CashTransferCardResponse',
    required: ['id', 'version', 'occurred_at', 'source', 'target', 'rate', 'description', 'deleted_at', 'edit_blocked_reason', 'actions'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'version', description: 'Передаётся в правку: защита от потерянных чужих изменений', type: 'string'),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
        new OA\Property(property: 'source', ref: new Model(type: CashTransferLeg::class)),
        new OA\Property(property: 'target', ref: new Model(type: CashTransferLeg::class)),
        new OA\Property(property: 'rate', description: 'Курс из фактических сумм; null — одна валюта', required: ['base', 'quote', 'value'], properties: [
            new OA\Property(property: 'base', type: 'string', example: 'RUB'),
            new OA\Property(property: 'quote', type: 'string', example: 'USD'),
            new OA\Property(property: 'value', type: 'string', example: '0.010526038788452935'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'edit_blocked_reason', description: 'Почему перевод нельзя изменить; null — можно', type: 'string', nullable: true),
        new OA\Property(property: 'actions', required: ['edit', 'delete', 'restore'], properties: [
            new OA\Property(property: 'edit', type: 'boolean'),
            new OA\Property(property: 'delete', type: 'boolean'),
            new OA\Property(property: 'restore', type: 'boolean'),
        ], type: 'object'),
    ],
)]
final readonly class CashTransferCardResponse
{
    public function __construct(private CashTransfer $transfer, private bool $canWrite)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $transfer = $this->transfer;
        $deleted = $transfer->isDeleted();
        $blocked = CashTransferPage::editBlockedReason($transfer);

        return [
            'id' => $transfer->getId(),
            'version' => $transfer->getVersionToken(),
            'occurred_at' => $transfer->getSourceTransaction()->getOccurredAt()->format('Y-m-d'),
            'source' => (new CashTransferLeg($transfer->getSourceTransaction()))->toArray(),
            'target' => (new CashTransferLeg($transfer->getTargetTransaction()))->toArray(),
            'rate' => null === $transfer->getEffectiveRate() ? null : [
                'base' => $transfer->getRateBaseCurrency(),
                'quote' => $transfer->getRateQuoteCurrency(),
                'value' => $transfer->getEffectiveRate(),
            ],
            'description' => $transfer->getSourceTransaction()->getDescription(),
            'deleted_at' => $transfer->getDeletedAt()?->format(\DATE_ATOM),
            'edit_blocked_reason' => $blocked,
            'actions' => [
                'edit' => $this->canWrite && null === $blocked,
                'delete' => $this->canWrite && !$deleted,
                'restore' => $this->canWrite && $deleted,
            ],
        ];
    }
}
