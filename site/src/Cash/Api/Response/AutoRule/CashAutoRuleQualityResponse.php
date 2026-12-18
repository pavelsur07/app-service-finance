<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Http\CashAutoRuleRevisionQualityView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Качество версии правила: вкладки показателей со счётчиками, точность и операции выбранного показателя. */
#[OA\Schema(
    schema: 'CashAutoRuleQualityResponse',
    required: ['rule', 'revision', 'metric', 'period', 'period_note', 'tabs', 'checked', 'verified_accuracy', 'correction_rate', 'can_search_exclusion', 'can_write', 'operations'],
    properties: [
        new OA\Property(property: 'rule', required: ['id', 'name', 'revision'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'revision', description: 'Текущая версия правила', type: 'integer'),
        ], type: 'object'),
        new OA\Property(property: 'revision', description: 'Просматриваемая версия', type: 'integer'),
        new OA\Property(property: 'metric', required: ['value', 'label'], properties: [new OA\Property(property: 'value', type: 'string'), new OA\Property(property: 'label', type: 'string')], type: 'object'),
        new OA\Property(property: 'period', required: ['from', 'to'], properties: [new OA\Property(property: 'from', type: 'string', format: 'date'), new OA\Property(property: 'to', type: 'string', format: 'date')], type: 'object'),
        new OA\Property(property: 'period_note', description: 'Примечание о начале учёта совпадений или конфликтов', type: 'string', nullable: true),
        new OA\Property(property: 'tabs', description: 'Все шесть показателей', type: 'array', items: new OA\Items(required: ['value', 'label', 'short_label', 'count', 'current'], properties: [
            new OA\Property(property: 'value', type: 'string', enum: ['assigned', 'corrected', 'conflicts', 'confirmed', 'unknown', 'matched']),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'short_label', type: 'string'),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'current', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'checked', description: 'Проверено: исправлено + подтверждено', type: 'integer'),
        new OA\Property(property: 'verified_accuracy', description: 'Проверенная точность, %, один знак; null — «—»', type: 'number', nullable: true),
        new OA\Property(property: 'correction_rate', description: 'Доля исправлений, %, один знак; null — «—»', type: 'number', nullable: true),
        new OA\Property(property: 'can_search_exclusion', description: 'Показать «Найти исключение для правила» (вместе с can_write)', type: 'boolean'),
        new OA\Property(property: 'can_write', type: 'boolean'),
        new OA\Property(property: 'operations', ref: new Model(type: CashAutoRuleOperationsPage::class)),
    ],
)]
final readonly class CashAutoRuleQualityResponse
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    public static function fromView(CashAutoRuleRevisionQualityView $view, bool $canWrite): self
    {
        $metric = $view->metric;
        $from = $view->period->from;
        $since = $view->observedSince;
        $accuracy = $view->counts->verifiedAccuracy();
        $correction = $view->counts->correctionRate();

        return new self([
            'rule' => ['id' => (string) $view->rule->getId(), 'name' => $view->rule->getName(), 'revision' => $view->rule->getRevision()],
            'revision' => $view->revision,
            'metric' => ['value' => $metric->value, 'label' => $metric->label()],
            'period' => ['from' => $from->format('Y-m-d'), 'to' => $view->period->to->format('Y-m-d')],
            'period_note' => match (true) {
                CashAutoRuleQualityMetric::MATCHED === $metric && null === $since => 'Учёт совпадений начнётся при первой обработке операции.',
                CashAutoRuleQualityMetric::MATCHED === $metric && $from < $since => 'Совпадения учитываются с '.$since->format('d.m.Y').'.',
                CashAutoRuleQualityMetric::CONFLICTS === $metric && null === $since => 'Учёт конфликтов начнётся при первой обработке операции.',
                null !== $since && $from < $since => 'Конфликты учитываются с '.$since->format('d.m.Y').'.',
                default => null,
            },
            'tabs' => array_map(static fn (CashAutoRuleQualityMetric $item): array => [
                'value' => $item->value,
                'label' => $item->label(),
                'short_label' => $item->shortLabel(),
                'count' => match ($item) {
                    CashAutoRuleQualityMetric::ASSIGNED => $view->counts->assigned,
                    CashAutoRuleQualityMetric::CORRECTED => $view->counts->corrected,
                    CashAutoRuleQualityMetric::CONFLICTS => $view->counts->conflicts,
                    CashAutoRuleQualityMetric::CONFIRMED => $view->counts->confirmed,
                    CashAutoRuleQualityMetric::UNKNOWN => $view->counts->unknown,
                    CashAutoRuleQualityMetric::MATCHED => $view->counts->matched,
                },
                'current' => $item === $metric,
            ], CashAutoRuleQualityMetric::cases()),
            'checked' => $view->counts->checked(),
            'verified_accuracy' => null === $accuracy ? null : round($accuracy, 1),
            'correction_rate' => null === $correction ? null : round($correction, 1),
            'can_search_exclusion' => $view->canSearchExclusion,
            'can_write' => $canWrite,
            'operations' => CashAutoRuleOperationsPage::fromPager($view->pager)->toArray(),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}
