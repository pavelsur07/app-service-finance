<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleCoverage;
use App\Cash\Http\CashAutoRuleCompanyQualityView;
use OpenApi\Attributes as OA;

/** Качество автоправил компании: покрытие по дате платежа и расчёты за период. */
#[OA\Schema(
    schema: 'CashAutoRuleCompanyQualityResponse',
    required: ['period', 'coverage', 'evaluation'],
    properties: [
        new OA\Property(property: 'period', required: ['from', 'to'], properties: [new OA\Property(property: 'from', type: 'string', format: 'date'), new OA\Property(property: 'to', type: 'string', format: 'date')], type: 'object'),
        new OA\Property(property: 'coverage', description: 'Только строки с допустимыми операциями; пусто — «За этот период нет допустимых операций.»', type: 'array', items: new OA\Items(
            required: ['currency', 'direction', 'direction_label', 'eligible', 'covered', 'unattributed', 'eligible_amount', 'covered_amount', 'count_rate', 'amount_rate'],
            properties: [
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
                new OA\Property(property: 'direction_label', type: 'string'),
                new OA\Property(property: 'eligible', type: 'integer'),
                new OA\Property(property: 'covered', type: 'integer'),
                new OA\Property(property: 'unattributed', type: 'integer'),
                new OA\Property(property: 'eligible_amount', type: 'string'),
                new OA\Property(property: 'covered_amount', type: 'string'),
                new OA\Property(property: 'count_rate', description: 'Доля операций, %, один знак', type: 'number', nullable: true),
                new OA\Property(property: 'amount_rate', description: 'Доля суммы, %, два знака; null — «—»', type: 'string', nullable: true),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'evaluation', required: ['has_data', 'observed_since', 'observed', 'no_match', 'category_conflict'], properties: [
            new OA\Property(property: 'has_data', description: 'false — «За этот период нет данных о расчётах.»', type: 'boolean'),
            new OA\Property(property: 'observed_since', type: 'string', format: 'date', nullable: true),
            new OA\Property(property: 'observed', type: 'integer'),
            new OA\Property(property: 'no_match', type: 'integer'),
            new OA\Property(property: 'category_conflict', type: 'integer'),
        ], type: 'object'),
    ],
)]
final readonly class CashAutoRuleCompanyQualityResponse
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    public static function fromView(CashAutoRuleCompanyQualityView $view): self
    {
        $coverage = array_values(array_filter($view->coverage, static fn (CashAutoRuleCoverage $row): bool => $row->eligible > 0));
        $countRate = static fn (CashAutoRuleCoverage $row): ?float => null === $row->countRate() ? null : round($row->countRate(), 1);

        return new self([
            'period' => ['from' => $view->period->from->format('Y-m-d'), 'to' => $view->period->to->format('Y-m-d')],
            'coverage' => array_map(static fn (CashAutoRuleCoverage $row): array => [
                'currency' => $row->currency,
                'direction' => $row->direction->value,
                'direction_label' => $row->directionLabel(),
                'eligible' => $row->eligible,
                'covered' => $row->covered,
                'unattributed' => $row->unattributed,
                'eligible_amount' => $row->eligibleAmount,
                'covered_amount' => $row->coveredAmount,
                'count_rate' => $countRate($row),
                'amount_rate' => $row->amountRate(),
            ], $coverage),
            'evaluation' => [
                'has_data' => null !== $view->observedSince && $view->observed > 0,
                'observed_since' => $view->observedSince?->format('Y-m-d'),
                'observed' => $view->observed,
                'no_match' => $view->noMatch,
                'category_conflict' => $view->categoryConflict,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}
