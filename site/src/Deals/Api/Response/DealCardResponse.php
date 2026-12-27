<?php

declare(strict_types=1);

namespace App\Deals\Api\Response;

use App\Deals\Entity\Deal;
use App\Deals\Entity\DealAdjustment;
use App\Deals\Entity\DealCharge;
use App\Deals\Entity\DealItem;
use App\Deals\Enum\DealAdjustmentType;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealItemKind;
use App\Deals\Enum\DealStatus;
use App\Deals\Enum\DealType;
use OpenApi\Attributes as OA;

/** Карточка сделки целиком; её же возвращает каждое изменение, чтобы остров не перечитывал сделку. */
#[OA\Schema(
    schema: 'DealCardResponse',
    required: ['id', 'number', 'title', 'type', 'channel', 'status', 'recognized_at', 'counterparty', 'total_amount', 'total_direct_cost', 'margin', 'items', 'charges', 'adjustments'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'number', type: 'string'),
        new OA\Property(property: 'title', type: 'string', nullable: true),
        new OA\Property(property: 'type', type: 'string', enum: [DealType::SALE->value, DealType::SERVICE->value, DealType::WORK->value, DealType::CONTRACT->value, DealType::PROJECT->value]),
        new OA\Property(property: 'channel', type: 'string', enum: [DealChannel::SHOP->value, DealChannel::RETAIL->value, DealChannel::WHOLESALE->value, DealChannel::SERVICES->value, DealChannel::OTHER->value]),
        new OA\Property(property: 'status', type: 'string', enum: [DealStatus::DRAFT->value, DealStatus::CONFIRMED->value, DealStatus::CANCELLED->value]),
        new OA\Property(property: 'recognized_at', type: 'string', format: 'date'),
        new OA\Property(property: 'counterparty', type: 'object', nullable: true, required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ]),
        new OA\Property(property: 'total_amount', description: 'decimal-строка', type: 'string', example: '1500.00'),
        new OA\Property(property: 'total_direct_cost', description: 'decimal-строка', type: 'string', example: '1500.00'),
        new OA\Property(property: 'margin', description: 'Сумма минус прямые расходы, decimal-строка', type: 'string', example: '1500.00'),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(type: 'object', required: ['id', 'name', 'kind', 'unit', 'qty', 'price', 'amount'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'kind', type: 'string', enum: [DealItemKind::GOOD->value, DealItemKind::SERVICE->value, DealItemKind::WORK->value, DealItemKind::TRIP->value]),
            new OA\Property(property: 'unit', type: 'string', nullable: true),
            new OA\Property(property: 'qty', type: 'string'),
            new OA\Property(property: 'price', type: 'string'),
            new OA\Property(property: 'vatMode', type: 'string', nullable: true, enum: ['included', 'extra', 'exempt']),
            new OA\Property(property: 'vatRate', type: 'integer', nullable: true),
            new OA\Property(property: 'vatAmount', type: 'string', nullable: true),
            new OA\Property(property: 'netAmount', type: 'string', nullable: true),
            new OA\Property(property: 'plannedCost', type: 'string', nullable: true),
            new OA\Property(property: 'amount', type: 'string'),
        ])),
        new OA\Property(property: 'charges', type: 'array', items: new OA\Items(type: 'object', required: ['id', 'charge_type_id', 'charge_type', 'recognized_at', 'amount', 'comment'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'inputVat', type: 'string', nullable: true),
            new OA\Property(property: 'deductibleVat', type: 'string', nullable: true),
            new OA\Property(property: 'cost', type: 'string'),
            new OA\Property(property: 'expenseCategoryId', type: 'string', format: 'uuid'),
            new OA\Property(property: 'charge_type_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'charge_type', description: 'Название типа расходов', type: 'string'),
            new OA\Property(property: 'recognized_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'comment', type: 'string', nullable: true),
        ])),
        new OA\Property(property: 'adjustments', type: 'array', items: new OA\Items(type: 'object', required: ['id', 'type', 'recognized_at', 'amount', 'comment'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'type', type: 'string', enum: [DealAdjustmentType::RETURN->value, DealAdjustmentType::DISCOUNT->value, DealAdjustmentType::CORRECTION->value]),
            new OA\Property(property: 'recognized_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', description: 'Возврат и скидка — без знака, уменьшают сумму сделки; исправление — со знаком: минус уменьшает', type: 'string'),
            new OA\Property(property: 'comment', type: 'string', nullable: true),
        ])),
    ],
)]
final readonly class DealCardResponse
{
    private function __construct(private Deal $deal)
    {
    }

    public static function fromDeal(Deal $deal): self
    {
        return new self($deal);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $deal = $this->deal;
        $counterparty = $deal->getCounterparty();
        $items = $deal->getItems()->toArray();
        usort($items, static fn (DealItem $a, DealItem $b): int => $a->getLineIndex() <=> $b->getLineIndex());
        // ID — UUIDv7 с меткой времени: в пределах дня строки идут в порядке добавления.
        $byDate = static fn (DealCharge|DealAdjustment $a, DealCharge|DealAdjustment $b): int => [$a->getRecognizedAt(), $a->getId()] <=> [$b->getRecognizedAt(), $b->getId()];
        $charges = $deal->getCharges()->toArray();
        usort($charges, $byDate);
        $adjustments = $deal->getAdjustments()->toArray();
        usort($adjustments, $byDate);

        return [
            'id' => $deal->getId(),
            'number' => $deal->getNumber(),
            'title' => $deal->getTitle(),
            'type' => $deal->getType()->value,
            'channel' => $deal->getChannel()->value,
            'status' => $deal->getStatus()->value,
            'recognized_at' => $deal->getRecognizedAt()->format('Y-m-d'),
            'counterparty' => null === $counterparty ? null : ['id' => $counterparty->getId(), 'name' => $counterparty->getDisplayName() ?? $counterparty->getName()],
            'total_amount' => self::decimal($deal->getTotalAmount()),
            'total_direct_cost' => self::decimal($deal->getTotalDirectCost()),
            'margin' => bcsub($deal->getTotalAmount(), $deal->getTotalDirectCost(), 2),
            'items' => array_map(static fn (DealItem $item): array => [
                'id' => $item->getId(),
                'name' => $item->getName(),
                'kind' => $item->getKind()->value,
                'unit' => $item->getUnit(),
                'qty' => self::decimal($item->getQty()),
                'price' => self::decimal($item->getPrice()),
                'amount' => self::decimal($item->getAmount()),
                ...((null === $item->getVatMode() && null === $item->getPlannedCost()) ? [] : [
                    'vatMode' => $item->getVatMode(),
                    'vatRate' => $item->getVatRate(),
                    'vatAmount' => $item->getVatAmount(),
                    'netAmount' => null === $item->getVatAmount() ? null : bcsub($item->getAmount(), $item->getVatAmount(), 2),
                    'plannedCost' => $item->getPlannedCost(),
                ]),
            ], $items),
            'charges' => array_map(static fn (DealCharge $charge): array => [
                'id' => $charge->getId(),
                ...(null === $charge->expenseCategoryId() ? [] : ['expenseCategoryId' => $charge->expenseCategoryId()]),
                'charge_type_id' => $charge->getChargeType()?->getId(),
                'charge_type' => $charge->getChargeType()?->getName() ?? '—',
                'recognized_at' => $charge->getRecognizedAt()->format('Y-m-d'),
                'amount' => self::decimal($charge->getAmount()),
                'comment' => $charge->getComment(),
                ...(null === $charge->getInputVat() ? [] : ['inputVat' => $charge->getInputVat(), 'deductibleVat' => $charge->getDeductibleVat(), 'cost' => $charge->cost()]),
            ], $charges),
            'adjustments' => array_map(static fn (DealAdjustment $adjustment): array => [
                'id' => $adjustment->getId(),
                'type' => $adjustment->getType()->value,
                'recognized_at' => $adjustment->getRecognizedAt()->format('Y-m-d'),
                'amount' => self::decimal($adjustment->getAmount()),
                'comment' => $adjustment->getComment(),
            ], $adjustments),
        ];
    }

    /** До перечитывания из БД сущность держит значение как ввели («2»), после — «2.00»: ответ всегда второй. */
    private static function decimal(string $value): string
    {
        return bcadd($value, '0', 2);
    }
}
