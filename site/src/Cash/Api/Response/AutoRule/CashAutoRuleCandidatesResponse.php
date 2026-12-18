<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Application\DTO\CashAiRuleProposal;
use App\Cash\Application\DTO\CashRuleCandidateEvidence;
use App\Cash\Application\DTO\CashRulePhraseExample;
use App\Cash\Application\DTO\CashRulePhraseReview;
use App\Cash\Application\DTO\CashRulePhraseTarget;
use App\Cash\Application\DTO\CashTransactionAutoRuleCandidate;
use App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Http\CashRuleCandidatesView;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Кандидаты автоправил: строгий поиск, проверка на отдельном периоде, поиск фраз с ИИ, предложения ИИ.
 * Отклонённые кандидаты уже убраны. Кнопки изменения — только при can_write.
 */
#[OA\Schema(
    schema: 'CashAutoRuleCandidatesResponse',
    required: ['can_write', 'strict', 'verified', 'phrase', 'ai'],
    properties: [
        new OA\Property(property: 'can_write', type: 'boolean'),
        new OA\Property(property: 'strict', required: ['date_from', 'date_to', 'min_samples', 'min_distinct_dates', 'max_candidates', 'truncated', 'items'], properties: [
            new OA\Property(property: 'date_from', type: 'string', format: 'date'),
            new OA\Property(property: 'date_to', type: 'string', format: 'date'),
            new OA\Property(property: 'min_samples', type: 'integer'),
            new OA\Property(property: 'min_distinct_dates', type: 'integer'),
            new OA\Property(property: 'max_candidates', type: 'integer'),
            new OA\Property(property: 'truncated', description: '«Показаны первые {max_candidates} кандидатов.»', type: 'boolean'),
            new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['key', 'field_label', 'value_label', 'operation_type_label', 'category_name', 'sample_count', 'distinct_date_count', 'examples'], properties: [
                new OA\Property(property: 'key', description: 'Ключ для ?candidate= формы и отклонения', type: 'string'),
                new OA\Property(property: 'field_label', type: 'string'),
                new OA\Property(property: 'value_label', type: 'string'),
                new OA\Property(property: 'operation_type_label', type: 'string'),
                new OA\Property(property: 'category_name', type: 'string'),
                new OA\Property(property: 'sample_count', type: 'integer'),
                new OA\Property(property: 'distinct_date_count', type: 'integer'),
                new OA\Property(property: 'examples', type: 'array', items: new OA\Items(required: ['id', 'date'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'date', type: 'string', format: 'date')], type: 'object')),
            ], type: 'object')),
        ], type: 'object'),
        new OA\Property(property: 'verified', required: ['limit', 'truncated', 'max_candidates', 'items'], properties: [
            new OA\Property(property: 'limit', description: 'Не null — выборка больше лимита: «Расширенный поиск рассчитан на выборку до {limit} подтверждённых операций…», items пуст', type: 'integer', nullable: true),
            new OA\Property(property: 'truncated', type: 'boolean'),
            new OA\Property(property: 'max_candidates', type: 'integer'),
            new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['key', 'value_label', 'category_name', 'operation_type_label', 'conditions', 'sample_count', 'distinct_date_count', 'evidence', 'examples', 'draft_label'], properties: [
                new OA\Property(property: 'key', type: 'string'),
                new OA\Property(property: 'value_label', type: 'string'),
                new OA\Property(property: 'category_name', type: 'string'),
                new OA\Property(property: 'operation_type_label', type: 'string'),
                new OA\Property(property: 'conditions', description: 'Доп. условия: «Поле · значение[–до]»', type: 'array', items: new OA\Items(type: 'string')),
                new OA\Property(property: 'sample_count', type: 'integer'),
                new OA\Property(property: 'distinct_date_count', type: 'integer'),
                new OA\Property(property: 'evidence', nullable: true, allOf: [new OA\Schema(ref: new Model(type: CashAutoRuleCandidateEvidence::class))]),
                new OA\Property(property: 'examples', type: 'array', items: new OA\Items(required: ['id', 'date'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'date', type: 'string', format: 'date')], type: 'object')),
                new OA\Property(property: 'draft_label', description: '«Уточнить черновик» при контрпримерах, иначе «Подготовить черновик»', type: 'string'),
            ], type: 'object')),
        ], type: 'object'),
        new OA\Property(property: 'phrase', required: ['available', 'notice', 'refinement', 'targets', 'searches', 'review'], properties: [
            new OA\Property(property: 'available', description: 'Поиск фраз разрешён настройками и бюджетом ИИ', type: 'boolean'),
            new OA\Property(property: 'notice', description: 'Почему формы поиска нет', type: 'string', nullable: true),
            new OA\Property(property: 'refinement', description: 'Поиск исключения для правила (?rule=); форма — при available и can_write', required: ['rule_id', 'rule_name', 'revision', 'target'], properties: [
                new OA\Property(property: 'rule_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'rule_name', type: 'string'),
                new OA\Property(property: 'revision', type: 'integer'),
                new OA\Property(property: 'target', description: '«{контрагент}/{направление}/{статья}» для запроса поиска', type: 'string'),
            ], type: 'object', nullable: true),
            new OA\Property(property: 'targets', description: 'Варианты «Контрагент и статья»', type: 'array', items: new OA\Items(required: ['value', 'label'], properties: [
                new OA\Property(property: 'value', type: 'string'),
                new OA\Property(property: 'label', type: 'string'),
            ], type: 'object')),
            new OA\Property(property: 'searches', description: 'Последние 30 поисков', type: 'array', items: new OA\Items(required: ['task_id', 'counterparty_name', 'category_name', 'exclusion', 'status', 'status_text', 'reviewable'], properties: [
                new OA\Property(property: 'task_id', type: 'string', format: 'uuid', nullable: true),
                new OA\Property(property: 'counterparty_name', type: 'string'),
                new OA\Property(property: 'category_name', type: 'string'),
                new OA\Property(property: 'exclusion', type: 'boolean'),
                new OA\Property(property: 'status', type: 'string', nullable: true),
                new OA\Property(property: 'status_text', type: 'string'),
                new OA\Property(property: 'reviewable', description: 'status_text — ссылка на ?search={task_id}#phrase-review', type: 'boolean'),
            ], type: 'object')),
            new OA\Property(property: 'review', description: 'Проверка найденной фразы (?search=)', required: ['task_id', 'exclusion', 'title', 'dismissed', 'evidence', 'checking', 'prior', 'candidate', 'blocked_reason'], properties: [
                new OA\Property(property: 'task_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'exclusion', type: 'boolean'),
                new OA\Property(property: 'title', type: 'string'),
                new OA\Property(property: 'dismissed', description: '«Это предложение отклонено.» — остальное не показывать', type: 'boolean'),
                new OA\Property(property: 'evidence', description: 'null — «Проверка по общей истории подтверждений.»', nullable: true, allOf: [new OA\Schema(ref: new Model(type: CashAutoRuleCandidateEvidence::class))]),
                new OA\Property(property: 'checking', type: 'array', items: new OA\Items(required: ['group', 'label', 'count', 'examples'], properties: [new OA\Property(property: 'group', type: 'string', enum: ['target', 'other', 'excludedTarget', 'excludedOther']), new OA\Property(property: 'label', type: 'string'), new OA\Property(property: 'count', type: 'integer'), new OA\Property(property: 'examples', type: 'array', items: new OA\Items(required: ['id', 'occurred_at', 'category_name', 'description'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'occurred_at', type: 'string', format: 'date'), new OA\Property(property: 'category_name', type: 'string'), new OA\Property(property: 'description', type: 'string')], type: 'object'))], type: 'object')),
                new OA\Property(property: 'prior', description: 'До проверочного периода', required: ['from', 'to', 'groups'], properties: [
                    new OA\Property(property: 'from', type: 'string', format: 'date'),
                    new OA\Property(property: 'to', type: 'string', format: 'date'),
                    new OA\Property(property: 'groups', type: 'array', items: new OA\Items(required: ['group', 'label', 'count', 'examples'], properties: [new OA\Property(property: 'group', type: 'string', enum: ['target', 'other', 'excludedTarget', 'excludedOther']), new OA\Property(property: 'label', type: 'string'), new OA\Property(property: 'count', type: 'integer'), new OA\Property(property: 'examples', type: 'array', items: new OA\Items(required: ['id', 'occurred_at', 'category_name', 'description'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'occurred_at', type: 'string', format: 'date'), new OA\Property(property: 'category_name', type: 'string'), new OA\Property(property: 'description', type: 'string')], type: 'object'))], type: 'object')),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'candidate', description: 'Черновик по фразе: source_rule_id — правка правила с ?exclusion={task_id}, иначе новое правило ?candidate={task_id}', required: ['key', 'source_rule_id', 'action_label'], properties: [
                    new OA\Property(property: 'key', type: 'string'),
                    new OA\Property(property: 'source_rule_id', type: 'string', format: 'uuid', nullable: true),
                    new OA\Property(property: 'action_label', type: 'string'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'blocked_reason', description: 'Почему черновика нет', type: 'string', nullable: true),
            ], type: 'object', nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'ai', required: ['min_confirmed', 'truncated', 'items'], properties: [
            new OA\Property(property: 'min_confirmed', type: 'integer'),
            new OA\Property(property: 'truncated', description: '«Показаны первые {items.length} кандидатов.»', type: 'boolean'),
            new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['key', 'counterparty_name', 'direction_label', 'category_name', 'confirmed', 'pending', 'sample_transaction_id'], properties: [
                new OA\Property(property: 'key', type: 'string'),
                new OA\Property(property: 'counterparty_name', type: 'string'),
                new OA\Property(property: 'direction_label', type: 'string'),
                new OA\Property(property: 'category_name', type: 'string'),
                new OA\Property(property: 'confirmed', type: 'integer'),
                new OA\Property(property: 'pending', type: 'integer'),
                new OA\Property(property: 'sample_transaction_id', description: 'Для ?fromTransaction= формы', type: 'string', format: 'uuid'),
            ], type: 'object')),
        ], type: 'object'),
    ],
)]
final readonly class CashAutoRuleCandidatesResponse
{
    private const PHRASE_GROUPS = [
        'target' => 'Выбрана предлагаемая статья',
        'other' => 'Человек выбрал другую статью',
        'excludedTarget' => 'Исключение отсечёт операцию целевой статьи',
        'excludedOther' => 'Исключение отсечёт операцию другой статьи',
    ];

    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    public static function fromView(CashRuleCandidatesView $view, bool $canWrite): self
    {
        $verified = $view->verified;
        $refinement = $view->refinement;

        return new self([
            'can_write' => $canWrite,
            'strict' => [
                'date_from' => $view->dateFrom->format('Y-m-d'),
                'date_to' => $view->dateTo->format('Y-m-d'),
                'min_samples' => CashTransactionAutoRuleCandidateQuery::MIN_SAMPLES,
                'min_distinct_dates' => CashTransactionAutoRuleCandidateQuery::MIN_DISTINCT_DATES,
                'max_candidates' => CashTransactionAutoRuleCandidateQuery::MAX_CANDIDATES,
                'truncated' => $view->strictTruncated,
                'items' => array_map(static fn (CashTransactionAutoRuleCandidate $candidate): array => [
                    'key' => $candidate->key(),
                    'field_label' => $candidate->fieldLabel(),
                    'value_label' => $candidate->valueLabel,
                    'operation_type_label' => $candidate->operationTypeLabel(),
                    'category_name' => $candidate->categoryName,
                    'sample_count' => $candidate->sampleCount,
                    'distinct_date_count' => $candidate->distinctDateCount,
                    'examples' => $candidate->examples,
                ], $view->candidates),
            ],
            'verified' => [
                'limit' => $verified->limitExceeded ? CashRuleHistoryCandidates::HISTORY_LIMIT : null,
                'truncated' => $verified->truncated,
                'max_candidates' => CashTransactionAutoRuleCandidateQuery::MAX_CANDIDATES,
                'items' => $verified->limitExceeded ? [] : array_map(static fn (CashTransactionAutoRuleCandidate $candidate): array => [
                    'key' => $candidate->key(),
                    'value_label' => $candidate->valueLabel,
                    'category_name' => $candidate->categoryName,
                    'operation_type_label' => $candidate->operationTypeLabel(),
                    'conditions' => array_map(
                        static fn (array $condition): string => $condition['field']->label().' · '.$condition['value'].(isset($condition['valueTo']) ? '–'.$condition['valueTo'] : ''),
                        $candidate->conditions,
                    ),
                    'sample_count' => $candidate->sampleCount,
                    'distinct_date_count' => $candidate->distinctDateCount,
                    'evidence' => null === $candidate->evidence ? null : self::evidence($candidate->evidence),
                    'examples' => $candidate->examples,
                    'draft_label' => ($candidate->evidence->counterexamples ?? 0) > 0 ? 'Уточнить черновик' : 'Подготовить черновик',
                ], $verified->candidates),
            ],
            'phrase' => [
                'available' => $view->phraseAvailable,
                'notice' => match (true) {
                    !$view->phraseAvailable => 'Поиск фраз недоступен по настройкам или бюджету компании.',
                    [] === $view->phraseTargets => 'Для поиска нужны хотя бы два подтверждённых платежа одного контрагента по одной статье.',
                    default => null,
                },
                'refinement' => null === $refinement ? null : [
                    'rule_id' => (string) $refinement->ruleId,
                    'rule_name' => (string) $refinement->ruleName,
                    'revision' => (int) $refinement->ruleRevision,
                    'target' => self::target($refinement),
                ],
                'targets' => array_map(static fn (CashRulePhraseTarget $target): array => [
                    'value' => self::target($target),
                    'label' => $target->counterpartyName.' · '.(CashTransactionAutoRuleOperationType::INFLOW === $target->direction ? 'Приток' : 'Отток').' · '.$target->categoryName,
                ], $view->phraseTargets),
                'searches' => array_map(static fn (CashRulePhraseTarget $search): array => [
                    'task_id' => $search->taskId,
                    'counterparty_name' => $search->counterpartyName,
                    'category_name' => $search->categoryName,
                    'exclusion' => $search->exclusion,
                    'status' => $search->status,
                    'status_text' => $view->searchStatus($search),
                    'reviewable' => 'ready' === $search->status && !(null !== $search->candidateKey && isset($view->dismissed[$search->candidateKey])),
                ], $view->phraseSearches),
                'review' => null === $view->phraseReview ? null : self::review($view->phraseReview, $view->selectedSearch, $view->phraseDismissed),
            ],
            'ai' => [
                'min_confirmed' => CashCategorizationQuery::RULE_PROPOSAL_MIN_CONFIRMED,
                'truncated' => $view->aiTruncated,
                'items' => array_map(static fn (CashAiRuleProposal $proposal): array => [
                    'key' => $proposal->key(),
                    'counterparty_name' => $proposal->counterpartyName,
                    'direction_label' => $proposal->directionLabel(),
                    'category_name' => $proposal->categoryName,
                    'confirmed' => $proposal->confirmed,
                    'pending' => $proposal->pending,
                    'sample_transaction_id' => $proposal->sampleTransactionId,
                ], $view->aiProposals),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }

    private static function target(CashRulePhraseTarget $target): string
    {
        return $target->counterpartyId.'/'.$target->direction->value.'/'.$target->categoryId;
    }

    /** @return array<string, mixed> */
    private static function evidence(CashRuleCandidateEvidence $evidence): array
    {
        $byCategory = [];
        foreach ($evidence->mistakesByCategory as $category => $count) {
            $byCategory[] = ['category' => (string) $category, 'count' => $count];
        }

        return [
            'reason' => $evidence->reason,
            'training_from' => $evidence->trainingFrom,
            'training_to' => $evidence->trainingTo(),
            'checking_from' => $evidence->checkingFrom,
            'checking_to' => $evidence->checkingTo,
            'matches' => $evidence->matches,
            'correct' => $evidence->correct(),
            'counterexamples' => $evidence->counterexamples,
            'accuracy' => $evidence->accuracy(),
            'mistakes_by_category' => $byCategory,
            'mistakes' => $evidence->mistakes,
        ];
    }

    /** @return array<string, mixed> */
    private static function review(CashRulePhraseReview $review, string $taskId, bool $dismissed): array
    {
        $candidate = $review->candidate;

        return [
            'task_id' => $taskId,
            'exclusion' => $review->exclusion,
            'title' => $review->exclusion ? 'Проверка исключения' : 'Совпадения на подтверждённых платежах',
            'dismissed' => $dismissed,
            'evidence' => null === $review->evidence ? null : self::evidence($review->evidence),
            'checking' => self::phraseGroups($review->checking, $review->exclusion),
            'prior' => null === $review->prior || null === $review->priorFrom || null === $review->evidence ? null : [
                'from' => $review->priorFrom,
                'to' => $review->evidence->trainingTo(),
                'groups' => self::phraseGroups($review->prior, $review->exclusion),
            ],
            'candidate' => null === $candidate ? null : [
                'key' => $candidate->key(),
                'source_rule_id' => $candidate->sourceRuleId,
                'action_label' => null === $candidate->sourceRuleId ? 'Подготовить правило по фразе' : 'Уточнить правило с исключением',
            ],
            'blocked_reason' => match (true) {
                null !== $candidate => null,
                $review->sourceRuleChanged => 'Редакция правила изменилась. Откройте исправления текущей редакции.',
                default => 'В исходной выборке осталось недостаточно подтверждений для черновика.',
            },
        ];
    }

    /**
     * @param array{target: int, other: int, excludedTarget: int, excludedOther: int, examples: array{target: list<CashRulePhraseExample>, other: list<CashRulePhraseExample>, excludedTarget: list<CashRulePhraseExample>, excludedOther: list<CashRulePhraseExample>}, otherByCategory: array<string, int>} $matches
     *
     * @return list<array<string, mixed>>
     */
    private static function phraseGroups(array $matches, bool $exclusion): array
    {
        $groups = [];
        foreach ($matches['examples'] as $group => $examples) {
            if (!$exclusion && !\in_array($group, ['target', 'other'], true)) {
                continue;
            }
            $groups[] = [
                'group' => $group,
                'label' => self::PHRASE_GROUPS[$group],
                'count' => $matches[$group],
                'examples' => array_map(static fn (CashRulePhraseExample $payment): array => [
                    'id' => $payment->id,
                    'occurred_at' => substr($payment->occurredAt, 0, 10),
                    'category_name' => $payment->categoryName,
                    'description' => $payment->description,
                ], $examples),
            ];
        }

        return $groups;
    }
}
