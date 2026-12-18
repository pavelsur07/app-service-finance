<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Счётчик исхода с примерами (не больше пяти). Только схема OpenAPI: значения собирает CashAutoRulePreviewView. */
#[OA\Schema(schema: 'CashAutoRulePreviewCell', required: ['count', 'examples'], properties: [
    new OA\Property(property: 'count', type: 'integer'),
    new OA\Property(property: 'examples', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRulePreviewExample::class))),
])]
final readonly class CashAutoRulePreviewCell
{
}
