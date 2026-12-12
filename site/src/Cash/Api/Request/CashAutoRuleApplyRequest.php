<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashAutoRuleApplyRequest', required: ['rule_id'], properties: [
    new OA\Property(property: 'rule_id', description: 'Правило из предпросмотра: применяется, только если оно всё ещё победитель', type: 'string', format: 'uuid'),
])]
final readonly class CashAutoRuleApplyRequest
{
    public function __construct(
        #[SerializedName('rule_id')]
        #[Assert\NotBlank]
        #[Assert\Uuid(strict: false)]
        public string $ruleId = '',
    ) {
    }
}
