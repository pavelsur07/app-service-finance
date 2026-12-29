<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\RefundPlPlan;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Finance\Entity\Document;
use OpenApi\Attributes as OA;

/** Данные для решения «как учесть возврат в ОПиУ». Доступные решения и их влияние считает сервер. */
#[OA\Schema(
    schema: 'CashRefundPlResponse',
    required: ['original', 'refund', 'direction', 'currency', 'pl_category', 'decision', 'recognition', 'available', 'choices', 'version', 'different_analytics', 'can_decide'],
    properties: [
        new OA\Property(property: 'original', description: 'Исходная оплата', required: ['id', 'occurred_at', 'amount', 'document'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'document', required: ['id', 'date', 'amount'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'date', type: 'string', format: 'date'),
                new OA\Property(property: 'amount', type: 'string'),
            ], type: 'object', nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'refund', description: 'Возврат', required: ['id', 'occurred_at', 'amount', 'document'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'document', required: ['id', 'date', 'amount'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'date', type: 'string', format: 'date'),
                new OA\Property(property: 'amount', type: 'string'),
            ], type: 'object', nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'direction', description: 'Направление исходной оплаты', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
        new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
        new OA\Property(property: 'pl_category', type: 'string', nullable: true),
        new OA\Property(property: 'decision', type: 'string', enum: ['reverse', 'keep', 'exclude'], nullable: true),
        new OA\Property(property: 'recognition', description: 'К признанию по оплате, если документа нет', type: 'string'),
        new OA\Property(property: 'available', description: 'Осталось для сторно', type: 'string'),
        new OA\Property(property: 'choices', type: 'array', items: new OA\Items(required: ['choice', 'profit_change'], properties: [
            new OA\Property(property: 'choice', type: 'string', enum: ['reverse', 'keep', 'exclude', 'balance', 'reset']),
            new OA\Property(property: 'profit_change', type: 'string', example: '-1490.00'),
        ], type: 'object')),
        new OA\Property(property: 'version', type: 'string'),
        new OA\Property(property: 'different_analytics', description: 'Аналитика возврата отличается: сторно берёт её из оплаты', type: 'boolean'),
        new OA\Property(property: 'can_decide', type: 'boolean'),
    ],
)]
final readonly class CashRefundPlResponse
{
    public static function fromPlan(RefundPlPlan $plan, bool $canDecide): self
    {
        return new self([
            'original' => self::operation($plan->original, $plan->source),
            'refund' => self::operation($plan->refund, $plan->reversal),
            'direction' => $plan->original->getDirection()->value,
            'currency' => $plan->original->getCurrency(),
            'pl_category' => $plan->category?->getName(),
            'decision' => $plan->decision,
            'recognition' => $plan->recognition,
            'available' => $plan->available,
            'choices' => array_map(static fn (string $choice): array => ['choice' => $choice, 'profit_change' => $plan->profitChange($choice)], $plan->choices),
            'version' => $plan->version,
            'different_analytics' => $plan->differentAnalytics,
            'can_decide' => $canDecide,
        ]);
    }

    /** @return array{id: string, occurred_at: string, amount: string, document: array{id: string, date: string, amount: string}|null} */
    private static function operation(CashTransaction $tx, ?Document $document): array
    {
        // RefundPlReview пропускает только документ с одной строкой.
        $line = $document?->getOperations()->first() ?: null;

        return [
            'id' => (string) $tx->getId(),
            'occurred_at' => $tx->getOccurredAt()->format('Y-m-d'),
            'amount' => $tx->getAmount(),
            'document' => null === $document || null === $line ? null : ['id' => (string) $document->getId(), 'date' => $document->getDate()->format('Y-m-d'), 'amount' => $line->getAmount()],
        ];
    }

    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}
