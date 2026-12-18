<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/** Привязка названия продавца к контрагенту: проверка влияния, привязка, снятие. Ограничения — как у формы страницы. */
#[OA\Schema(schema: 'CashMerchantAliasChangeRequest', required: ['merchant', 'counterparty_id'], properties: [
    new OA\Property(property: 'merchant', description: 'Название продавца в выписке, до 160 символов', type: 'string', maxLength: 160),
    new OA\Property(property: 'counterparty_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'unlink', description: 'Только проверка влияния: true — снятие привязки, false — привязка', type: 'boolean', default: false),
])]
final readonly class CashMerchantAliasChangeRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 160)]
        public string $merchant = '',
        #[SerializedName('counterparty_id')]
        #[Assert\NotBlank(message: 'Выберите контрагента.')]
        public string $counterpartyId = '',
        public bool $unlink = false,
    ) {
    }
}
