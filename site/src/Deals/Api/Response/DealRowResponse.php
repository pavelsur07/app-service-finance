<?php

declare(strict_types=1);

namespace App\Deals\Api\Response;

use App\Deals\Entity\Deal;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealStatus;
use OpenApi\Attributes as OA;

/** Строка реестра сделок для острова; маржу считает сервер. */
#[OA\Schema(
    schema: 'DealRowResponse',
    required: ['id', 'number', 'title', 'recognized_at', 'channel', 'status', 'total_amount', 'total_direct_cost', 'margin'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'number', type: 'string'),
        new OA\Property(property: 'title', type: 'string', nullable: true),
        new OA\Property(property: 'recognized_at', type: 'string', format: 'date'),
        new OA\Property(property: 'channel', type: 'string', enum: [DealChannel::SHOP->value, DealChannel::RETAIL->value, DealChannel::WHOLESALE->value, DealChannel::SERVICES->value, DealChannel::OTHER->value]),
        new OA\Property(property: 'status', type: 'string', enum: [DealStatus::DRAFT->value, DealStatus::CONFIRMED->value, DealStatus::CANCELLED->value, DealStatus::CLOSED->value]),
        new OA\Property(property: 'total_amount', description: 'decimal-строка', type: 'string', example: '85000.00'),
        new OA\Property(property: 'total_direct_cost', description: 'decimal-строка', type: 'string', example: '60000.00'),
        new OA\Property(property: 'margin', description: 'Сумма минус прямые расходы, decimal-строка', type: 'string', example: '25000.00'),
    ],
)]
final readonly class DealRowResponse
{
    private function __construct(
        private string $id,
        private string $number,
        private ?string $title,
        private \DateTimeImmutable $recognizedAt,
        private DealChannel $channel,
        private DealStatus $status,
        private string $totalAmount,
        private string $totalDirectCost,
    ) {
    }

    public static function fromDeal(Deal $deal): self
    {
        return new self(
            (string) $deal->getId(),
            $deal->getNumber(),
            $deal->getTitle(),
            $deal->getRecognizedAt(),
            $deal->getChannel(),
            $deal->getStatus(),
            $deal->getTotalAmount(),
            $deal->getTotalDirectCost(),
        );
    }

    /**
     * @return array{id: string, number: string, title: string|null, recognized_at: string, channel: string, status: string, total_amount: string, total_direct_cost: string, margin: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'title' => $this->title,
            'recognized_at' => $this->recognizedAt->format('Y-m-d'),
            'channel' => $this->channel->value,
            'status' => $this->status->value,
            'total_amount' => $this->totalAmount,
            'total_direct_cost' => $this->totalDirectCost,
            'margin' => bcsub($this->totalAmount, $this->totalDirectCost, 2),
        ];
    }
}
