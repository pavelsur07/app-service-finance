<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleDiagnostics;
use App\Cash\Application\DTO\CashAutoRulePreviewImpact;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewResult;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Блоки «Что изменится после подтверждения» и «Диагностика условий» одного предпросмотра
 * (`CashTransactionAutoRulePreviewResult`): проверка правила, форма правила, привязка продавца.
 * Счётчики — по всей выборке, примеров — не больше пяти на исход. У влияния привязки продавца
 * диагностики нет — `diagnostics: null`.
 */
#[OA\Schema(
    schema: 'CashAutoRulePreviewView',
    required: ['scanned', 'outcomes', 'fields', 'diagnostics'],
    properties: [
        new OA\Property(property: 'scanned', description: 'Операций в выборке', type: 'integer'),
        new OA\Property(property: 'outcomes', description: 'Исходы в порядке показа', type: 'array', items: new OA\Items(
            required: ['key', 'label', 'count', 'examples'],
            properties: [
                new OA\Property(property: 'key', type: 'string', enum: ['newCategory', 'categoryIssue', 'matched', 'oldOnly', 'excluded', 'SKIPPED_LOCKED_PERIOD', 'SKIPPED_MANUAL_SPLIT']),
                new OA\Property(property: 'label', type: 'string'),
                new OA\Property(property: 'count', type: 'integer'),
                new OA\Property(property: 'examples', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRulePreviewExample::class))),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'fields', description: 'Различия по полям операции', type: 'array', items: new OA\Items(
            required: ['field', 'label', 'winner', 'value', 'conflict_added', 'conflict_removed'],
            properties: [
                new OA\Property(property: 'field', type: 'string', enum: ['cashflowCategory', 'projectDirection', 'responsibilityCenterId', 'counterparty']),
                new OA\Property(property: 'label', type: 'string'),
                new OA\Property(property: 'winner', ref: new Model(type: CashAutoRulePreviewCell::class)),
                new OA\Property(property: 'value', ref: new Model(type: CashAutoRulePreviewCell::class)),
                new OA\Property(property: 'conflict_added', ref: new Model(type: CashAutoRulePreviewCell::class)),
                new OA\Property(property: 'conflict_removed', ref: new Model(type: CashAutoRulePreviewCell::class)),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'diagnostics', description: 'null — у влияния привязки продавца диагностики нет', nullable: true, required: ['contradictions', 'equivalent', 'eligible', 'matched', 'coverage', 'coverage_percent', 'overlaps', 'ranking'], properties: [
            new OA\Property(property: 'contradictions', description: 'Поля с несовместимыми условиями', type: 'array', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'equivalent', description: 'Правила с совпадающим определением', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleRef::class))),
            new OA\Property(property: 'eligible', type: 'integer'),
            new OA\Property(property: 'matched', type: 'integer'),
            new OA\Property(property: 'coverage', description: 'no_eligible — нет допустимых операций; no_matches — совпадений нет; matched — есть охват', type: 'string', enum: ['no_eligible', 'no_matches', 'matched']),
            new OA\Property(property: 'coverage_percent', description: 'matched / eligible × 100, один знак', type: 'number', nullable: true),
            new OA\Property(property: 'overlaps', type: 'array', items: new OA\Items(required: ['rule', 'count', 'percent', 'examples'], properties: [
                new OA\Property(property: 'rule', ref: new Model(type: CashAutoRuleRef::class)),
                new OA\Property(property: 'count', type: 'integer'),
                new OA\Property(property: 'percent', description: 'count / eligible × 100, один знак', type: 'number'),
                new OA\Property(property: 'examples', type: 'array', items: new OA\Items(required: ['id', 'occurred_at', 'description'], properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
                    new OA\Property(property: 'description', description: 'Назначение или «Операция без назначения платежа»', type: 'string'),
                ], type: 'object')),
            ], type: 'object')),
            new OA\Property(property: 'ranking', description: 'Проверка нового порядка выбора; null — отличий нет', required: ['count', 'reviewed', 'reviewed_current', 'reviewed_candidate', 'conflict_changed', 'examples'], properties: [
                new OA\Property(property: 'count', description: 'Операций с отличиями', type: 'integer'),
                new OA\Property(property: 'reviewed', description: 'Проверено операций с вердиктом финансиста; 0 — абзац не показывать', type: 'integer'),
                new OA\Property(property: 'reviewed_current', type: 'integer'),
                new OA\Property(property: 'reviewed_candidate', type: 'integer'),
                new OA\Property(property: 'conflict_changed', description: 'В скольких операциях меняется состав конфликтов; null — абзац не показывать', type: 'integer', nullable: true),
                new OA\Property(property: 'examples', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRulePreviewExample::class))),
            ], type: 'object', nullable: true),
        ], type: 'object'),
    ],
)]
final readonly class CashAutoRulePreviewView
{
    /** Исходы блока «Что изменится» в порядке показа. */
    public const OUTCOMES = [
        'newCategory' => 'Впервые получат статью',
        'categoryIssue' => 'Статья недоступна или не подходит по направлению',
        'matched' => 'Подходят под предложенные условия',
        'oldOnly' => 'Перестанут подходить под правило',
        'excluded' => 'Исключены условиями',
        'SKIPPED_LOCKED_PERIOD' => 'Пропущены из-за закрытого периода',
        'SKIPPED_MANUAL_SPLIT' => 'Пропущены из-за ручной разбивки',
    ];

    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    public static function fromResult(CashTransactionAutoRulePreviewResult $preview): self
    {
        return self::build($preview->summary['scanned'], $preview->impact, $preview->diagnostics);
    }

    /** Влияние изменения привязки продавца: «Что изменится» без диагностики условий. */
    public static function fromImpact(int $scanned, CashAutoRulePreviewImpact $impact): self
    {
        return self::build($scanned, $impact, null);
    }

    private static function build(int $scanned, CashAutoRulePreviewImpact $impact, ?CashAutoRuleDiagnostics $diagnostics): self
    {
        $metrics = $impact->metrics;
        $outcomes = [];
        foreach (self::OUTCOMES as $key => $label) {
            $outcomes[] = ['key' => $key, 'label' => $label, ...self::cell($metrics[$key] ?? null)];
        }
        $fields = [];
        foreach (CashAutoRulePreviewImpact::FIELDS as $field => $label) {
            $fields[] = [
                'field' => $field,
                'label' => $label,
                'winner' => self::cell($metrics['winner.'.$field] ?? null),
                'value' => self::cell($metrics['value.'.$field] ?? null),
                'conflict_added' => self::cell($metrics['conflictAdded.'.$field] ?? null),
                'conflict_removed' => self::cell($metrics['conflictRemoved.'.$field] ?? null),
            ];
        }

        $ranking = $metrics['ranking_changed'] ?? null;
        $eligible = $diagnostics->eligible ?? 0;

        return new self([
            'scanned' => $scanned,
            'outcomes' => $outcomes,
            'fields' => $fields,
            'diagnostics' => null === $diagnostics ? null : [
                'contradictions' => $diagnostics->contradictions,
                'equivalent' => array_map(self::ref(...), $diagnostics->equivalent),
                'eligible' => $eligible,
                'matched' => $diagnostics->matched,
                'coverage' => match (true) {
                    0 === $eligible => 'no_eligible',
                    0 === $diagnostics->matched => 'no_matches',
                    default => 'matched',
                },
                'coverage_percent' => 0 === $eligible ? null : round(100 * $diagnostics->matched / $eligible, 1),
                'overlaps' => 0 === $eligible ? [] : array_values(array_map(static fn (array $overlap): array => [
                    'rule' => self::ref($overlap['rule']),
                    'count' => $overlap['count'],
                    'percent' => round(100 * $overlap['count'] / $eligible, 1),
                    'examples' => array_map(static fn (CashTransaction $operation): array => [
                        'id' => (string) $operation->getId(),
                        'occurred_at' => $operation->getOccurredAt()->format('Y-m-d'),
                        'description' => '' !== (string) $operation->getDescription() ? (string) $operation->getDescription() : 'Операция без назначения платежа',
                    ], $overlap['examples']),
                ], $diagnostics->overlaps)),
                'ranking' => null === $ranking ? null : [
                    'count' => $ranking['count'],
                    'reviewed' => $metrics['ranking_reviewed']['count'] ?? 0,
                    'reviewed_current' => $metrics['ranking_reviewed_current']['count'] ?? 0,
                    'reviewed_candidate' => $metrics['ranking_reviewed_candidate']['count'] ?? 0,
                    'conflict_changed' => $metrics['ranking_conflict_changed']['count'] ?? null,
                    'examples' => array_map(self::example(...), $ranking['examples']),
                ],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }

    /**
     * @param array{count: int, examples: list<array{transaction: CashTransaction, detail: string}>}|null $metric
     *
     * @return array{count: int, examples: list<array<string, string|null>>}
     */
    private static function cell(?array $metric): array
    {
        return ['count' => $metric['count'] ?? 0, 'examples' => array_map(self::example(...), $metric['examples'] ?? [])];
    }

    /**
     * @param array{transaction: CashTransaction, detail: string} $example
     *
     * @return array<string, string|null>
     */
    private static function example(array $example): array
    {
        $operation = $example['transaction'];

        return [
            'id' => (string) $operation->getId(),
            'occurred_at' => $operation->getOccurredAt()->format('Y-m-d'),
            'amount' => $operation->getAmount(),
            'currency' => $operation->getCurrency(),
            'description' => $operation->getDescription(),
            'detail' => $example['detail'],
        ];
    }

    /** @return array{id: string, name: string} */
    private static function ref(CashTransactionAutoRule $rule): array
    {
        return ['id' => (string) $rule->getId(), 'name' => $rule->getName()];
    }
}
