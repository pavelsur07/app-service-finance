<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;

#[OA\Schema(schema: 'CashAutoRuleRunConfirmRequest', required: ['confirm_replace'], properties: [
    new OA\Property(property: 'confirm_replace', description: 'Согласие на замену назначений автоправил и ИИ — обязательно в режиме replace_auto_assigned', type: 'boolean'),
])]
final readonly class CashAutoRuleRunConfirmRequest
{
    public function __construct(
        #[SerializedName('confirm_replace')]
        public bool $confirmReplace = false,
    ) {
    }
}
