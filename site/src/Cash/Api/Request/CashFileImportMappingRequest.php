<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;

#[OA\Schema(schema: 'CashFileImportMappingRequest', required: ['import_key', 'mapping'], properties: [
    new OA\Property(property: 'import_key', description: 'Ключ файла с экрана', type: 'string'),
    new OA\Property(property: 'mapping', ref: new Model(type: CashFileImportMapping::class)),
])]
final readonly class CashFileImportMappingRequest
{
    /** @param array<string, mixed> $mapping */
    public function __construct(
        #[SerializedName('import_key')]
        public string $importKey,
        public array $mapping,
    ) {
    }
}
