<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/** Выбранная оплата; версия — из подбора, чтобы не связать изменившиеся операции. */
#[OA\Schema]
final readonly class CashTransactionRefundLinkRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        #[SerializedName('original_id')]
        #[OA\Property(property: 'original_id', type: 'string', format: 'uuid')]
        public string $originalId,
        #[Assert\NotBlank]
        public string $version,
    ) {
    }
}
