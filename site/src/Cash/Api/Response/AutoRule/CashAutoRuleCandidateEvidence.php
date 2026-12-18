<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use OpenApi\Attributes as OA;

/** Проверка кандидата на отдельном периоде. Только схема OpenAPI: значения собирает CashAutoRuleCandidatesResponse. */
#[OA\Schema(schema: 'CashAutoRuleCandidateEvidence', required: ['reason', 'training_from', 'training_to', 'checking_from', 'checking_to', 'matches', 'correct', 'counterexamples', 'accuracy', 'mistakes_by_category', 'mistakes'], properties: [
    new OA\Property(property: 'reason', type: 'string'),
    new OA\Property(property: 'training_from', description: 'Период поиска', type: 'string', format: 'date'),
    new OA\Property(property: 'training_to', type: 'string', format: 'date'),
    new OA\Property(property: 'checking_from', description: 'Период проверки', type: 'string', format: 'date'),
    new OA\Property(property: 'checking_to', type: 'string', format: 'date'),
    new OA\Property(property: 'matches', description: '0 — «В проверочном периоде совпадений среди подтверждённых операций нет.»', type: 'integer'),
    new OA\Property(property: 'correct', description: 'С целевой статьёй', type: 'integer'),
    new OA\Property(property: 'counterexamples', description: 'С другой статьёй', type: 'integer'),
    new OA\Property(property: 'accuracy', description: '%, один знак', type: 'number', nullable: true),
    new OA\Property(property: 'mistakes_by_category', type: 'array', items: new OA\Items(required: ['category', 'count'], properties: [
        new OA\Property(property: 'category', type: 'string'),
        new OA\Property(property: 'count', type: 'integer'),
    ], type: 'object')),
    new OA\Property(property: 'mistakes', type: 'array', items: new OA\Items(required: ['id', 'date', 'category'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'date', type: 'string', format: 'date'),
        new OA\Property(property: 'category', type: 'string'),
    ], type: 'object')),
])]
final readonly class CashAutoRuleCandidateEvidence
{
}
