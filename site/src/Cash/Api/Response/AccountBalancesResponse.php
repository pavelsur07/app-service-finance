<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\AccountBalanceRow;
use OpenApi\Attributes as OA;

/** Отчёт «Остатки и счета»: счета и итоги по валютам; валюты между собой не складываются. */
#[OA\Schema(
    schema: 'AccountBalancesResponse',
    required: ['today', 'period', 'recalc_from', 'currencies'],
    properties: [
        new OA\Property(property: 'today', type: 'string', format: 'date'),
        new OA\Property(property: 'period', required: ['from', 'to'], properties: [
            new OA\Property(property: 'from', type: 'string', format: 'date'),
            new OA\Property(property: 'to', type: 'string', format: 'date'),
        ], type: 'object'),
        new OA\Property(property: 'recalc_from', description: 'С какой даты предложить пересчёт: закрытый период либо начало года', type: 'string', format: 'date'),
        new OA\Property(property: 'currencies', type: 'array', items: new OA\Items(required: ['currency', 'total', 'accounts', 'closing_by_type'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'closing_by_type', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
            new OA\Property(property: 'total', required: ['opening', 'inflow', 'outflow', 'closing', 'transfer_inflow', 'transfer_outflow', 'change', 'difference'], properties: [
                new OA\Property(property: 'transfer_inflow', type: 'string'),
                new OA\Property(property: 'transfer_outflow', type: 'string'),
                new OA\Property(property: 'change', type: 'string'),
                new OA\Property(property: 'difference', type: 'string'),

                new OA\Property(property: 'opening', type: 'string'),
                new OA\Property(property: 'inflow', type: 'string'),
                new OA\Property(property: 'outflow', type: 'string'),
                new OA\Property(property: 'closing', type: 'string'),
            ], type: 'object'),
            new OA\Property(property: 'accounts', type: 'array', items: new OA\Items(required: ['id', 'name', 'type_label', 'opening', 'inflow', 'outflow', 'closing', 'gap', 'type', 'last_digits', 'minimum_safe_balance', 'last_operation_date', 'transfer_inflow', 'transfer_outflow', 'change', 'closed', 'empty', 'below_minimum', 'stale', 'closed_balance'], properties: [
                new OA\Property(property: 'type', type: 'string'),
                new OA\Property(property: 'last_digits', type: 'string', nullable: true),
                new OA\Property(property: 'minimum_safe_balance', type: 'string'),
                new OA\Property(property: 'last_operation_date', type: 'string', nullable: true),
                new OA\Property(property: 'transfer_inflow', type: 'string'),
                new OA\Property(property: 'transfer_outflow', type: 'string'),
                new OA\Property(property: 'change', type: 'string'),
                new OA\Property(property: 'closed', type: 'boolean'),
                new OA\Property(property: 'empty', type: 'boolean'),
                new OA\Property(property: 'below_minimum', type: 'boolean'),
                new OA\Property(property: 'stale', type: 'boolean'),
                new OA\Property(property: 'closed_balance', type: 'boolean'),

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
        private array $rows, private \DateTimeImmutable $today,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $currencies = [];
        foreach ($this->rows as $row) {
            $currencies[$row->currency] ??= ['currency' => $row->currency, 'total' => array_fill_keys([...self::SUMS, 'transfer_inflow', 'transfer_outflow'], '0.00'), 'accounts' => []];
            foreach (self::SUMS as $sum) {
                $currencies[$row->currency]['total'][$sum] = bcadd($currencies[$row->currency]['total'][$sum], $row->{$sum}, 2);
            }

            $type = $row->type->value;
            $currencies[$row->currency]['closing_by_type'][$type] = bcadd($currencies[$row->currency]['closing_by_type'][$type] ?? '0', $row->closing, 2);
            $total = &$currencies[$row->currency]['total'];
            foreach (['inflow' => $row->transferInflow, 'outflow' => $row->transferOutflow] as $key => $value) {
                $total[$key] = bcsub($total[$key], $value, 2);
                $total['transfer_'.$key] = bcadd($total['transfer_'.$key], $value, 2);
            }
            unset($total);
            $current = $this->today->format('Y-m-d') === $this->to->format('Y-m-d');
            $currencies[$row->currency]['accounts'][] = [
                'type' => $row->type->value, 'last_digits' => $row->lastDigits, 'minimum_safe_balance' => $row->minimum,
                'last_operation_date' => $row->lastOperation, 'closed' => $row->closed, 'empty' => $row->empty,
                'transfer_inflow' => $row->transferInflow, 'transfer_outflow' => $row->transferOutflow,
                'change' => bcsub($row->closing, $row->opening, 2),
                'below_minimum' => $current && bccomp($row->minimum, '0', 2) > 0 && bccomp($row->closing, $row->minimum, 2) < 0,
                'closed_balance' => $current && $row->closed && 0 !== bccomp($row->closing, '0', 2),
                'stale' => $current && !$row->closed && 'bank' === $row->type->value && ($row->lastOperation ?? $row->openingDate) < $this->today->modify('-7 days')->format('Y-m-d'),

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

        foreach ($currencies as &$group) {
            $t = &$group['total'];
            $t['change'] = bcsub($t['closing'], $t['opening'], 2);
            $external = bcsub($t['inflow'], $t['outflow'], 2);
            $transfers = bcsub($t['transfer_inflow'], $t['transfer_outflow'], 2);
            $t['difference'] = bcsub($t['change'], bcadd($external, $transfers, 2), 2);
            unset($t);
        }
        unset($group);

        return [
            'today' => $this->today->format('Y-m-d'),
            'period' => ['from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')],
            'recalc_from' => $this->recalcFrom->format('Y-m-d'),
            'currencies' => array_values($currencies),
        ];
    }
}
