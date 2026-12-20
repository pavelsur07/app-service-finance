<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\AccountBalanceRow;
use OpenApi\Attributes as OA;

/** Отчёт «Остатки и счета»: счета и итоги по валютам; валюты между собой не складываются. */
#[OA\Schema(
    schema: 'AccountBalancesResponse',
    required: ['period', 'recalc_from', 'currencies'],
    properties: [
        new OA\Property(property: 'period', required: ['from', 'to'], properties: [
            new OA\Property(property: 'from', type: 'string', format: 'date'),
            new OA\Property(property: 'to', type: 'string', format: 'date'),
        ], type: 'object'),
        new OA\Property(property: 'recalc_from', description: 'С какой даты предложить пересчёт: закрытый период либо начало года', type: 'string', format: 'date'),
        new OA\Property(property: 'currencies', type: 'array', items: new OA\Items(required: ['currency', 'total', 'accounts'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'total', required: ['opening', 'inflow', 'outflow', 'closing'], properties: [
                new OA\Property(property: 'opening', type: 'string'),
                new OA\Property(property: 'inflow', type: 'string'),
                new OA\Property(property: 'outflow', type: 'string'),
                new OA\Property(property: 'closing', type: 'string'),
            ], type: 'object'),
            new OA\Property(property: 'accounts', type: 'array', items: new OA\Items(required: ['id', 'name', 'type_label', 'opening', 'inflow', 'outflow', 'closing', 'gap'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'type_label', type: 'string'),
                new OA\Property(property: 'opening', type: 'string'),
                new OA\Property(property: 'inflow', type: 'string'),
                new OA\Property(property: 'outflow', type: 'string'),
                new OA\Property(property: 'closing', type: 'string'),
                new OA\Property(property: 'gap', description: 'Строка не сходится: на конец − (на начало + поступления − расход); null — сходится; в mismatch не входит то, что объясняет начальный остаток внутри периода', required: ['reason', 'amount', 'opening_date'], properties: [
                    new OA\Property(property: 'reason', type: 'string', enum: ['initial_balance', 'before_opening', 'mismatch']),
                    new OA\Property(property: 'amount', type: 'string'),
                    new OA\Property(property: 'opening_date', type: 'string', format: 'date', nullable: true),
                ], type: 'object', nullable: true),
            ], type: 'object')),
        ], type: 'object')),
    ],
)]
final readonly class AccountBalancesResponse
{
    private const SUMS = ['opening', 'inflow', 'outflow', 'closing'];

    /** @param list<AccountBalanceRow> $rows */
    public function __construct(
        private \DateTimeImmutable $from,
        private \DateTimeImmutable $to,
        private \DateTimeImmutable $recalcFrom,
        private array $rows,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $currencies = [];
        foreach ($this->rows as $row) {
            $currencies[$row->currency] ??= ['currency' => $row->currency, 'total' => array_fill_keys(self::SUMS, '0.00'), 'accounts' => []];
            foreach (self::SUMS as $sum) {
                $currencies[$row->currency]['total'][$sum] = bcadd($currencies[$row->currency]['total'][$sum], $row->{$sum}, 2);
            }
            $currencies[$row->currency]['accounts'][] = [
                'id' => $row->id,
                'name' => $row->name,
                'type_label' => $row->type->label(),
                'opening' => $row->opening,
                'inflow' => $row->inflow,
                'outflow' => $row->outflow,
                'closing' => $row->closing,
                'gap' => null === $row->gap ? null : [
                    'reason' => $row->gap->reason->value,
                    'amount' => $row->gap->amount,
                    'opening_date' => $row->gap->openingDate?->format('Y-m-d'),
                ],
            ];
        }

        return [
            'period' => ['from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')],
            'recalc_from' => $this->recalcFrom->format('Y-m-d'),
            'currencies' => array_values($currencies),
        ];
    }
}
