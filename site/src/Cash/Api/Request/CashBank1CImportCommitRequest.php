<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;

#[OA\Schema(schema: 'CashBank1CImportCommitRequest', required: ['preview_id', 'overwrite_duplicates'], properties: [
    new OA\Property(property: 'preview_id', description: 'Предпросмотр с экрана', type: 'string'),
    new OA\Property(property: 'overwrite_duplicates', type: 'boolean'),
])]
final readonly class CashBank1CImportCommitRequest
{
    public function __construct(
        #[SerializedName('preview_id')]
        public string $previewId,
        #[SerializedName('overwrite_duplicates')]
        public bool $overwriteDuplicates,
    ) {
    }
}
