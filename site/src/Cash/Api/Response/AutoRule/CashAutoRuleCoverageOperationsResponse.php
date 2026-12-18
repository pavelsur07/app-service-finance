<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Pagerfanta\Pagerfanta;

/** Операции отчёта о покрытии: показатель, период, валюта и направление из ссылки отчёта. */
#[OA\Schema(
    schema: 'CashAutoRuleCoverageOperationsResponse',
    required: ['metric', 'period', 'currency', 'direction', 'operations'],
    properties: [
        new OA\Property(property: 'metric', required: ['value', 'label'], properties: [new OA\Property(property: 'value', type: 'string'), new OA\Property(property: 'label', type: 'string')], type: 'object'),
        new OA\Property(property: 'period', required: ['from', 'to'], properties: [new OA\Property(property: 'from', type: 'string', format: 'date'), new OA\Property(property: 'to', type: 'string', format: 'date')], type: 'object'),
        new OA\Property(property: 'currency', type: 'string', nullable: true),
        new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW'], nullable: true),
        new OA\Property(property: 'operations', ref: new Model(type: CashAutoRuleOperationsPage::class)),
    ],
)]
final readonly class CashAutoRuleCoverageOperationsResponse
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    /** @param Pagerfanta<array{id: string, occurred_at: string, description: ?string, amount: string, currency: string}> $pager */
    public static function from(CashAutoRuleCoverageMetric $metric, CashAutoRuleQualityPeriod $period, string $currency, string $direction, Pagerfanta $pager): self
    {
        return new self([
            'metric' => ['value' => $metric->value, 'label' => $metric->label()],
            'period' => ['from' => $period->from->format('Y-m-d'), 'to' => $period->to->format('Y-m-d')],
            'currency' => '' === $currency ? null : $currency,
            'direction' => '' === $direction ? null : $direction,
            'operations' => CashAutoRuleOperationsPage::fromPager($pager)->toArray(),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}
