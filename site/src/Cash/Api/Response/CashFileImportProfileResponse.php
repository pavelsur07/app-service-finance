<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Api\Request\CashFileImportMapping;
use App\Cash\Entity\Import\CashFileImportProfile;
use App\Cash\Service\Import\File\CashFileMappingValidator;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashFileImportProfileResponse', required: ['id', 'name', 'mapping', 'updated_at'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'mapping', ref: new Model(type: CashFileImportMapping::class)),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
final readonly class CashFileImportProfileResponse
{
    public function __construct(private CashFileImportProfile $profile)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $stored = $this->profile->getMapping();
        $mapping = [];
        foreach (CashFileMappingValidator::FIELDS as $field) {
            $mapping[$field] = is_string($stored[$field] ?? null) ? $stored[$field] : null;
        }

        return [
            'id' => (string) $this->profile->getId(),
            'name' => $this->profile->getName(),
            'mapping' => $mapping,
            'updated_at' => $this->profile->getUpdatedAt()->format(\DATE_ATOM),
        ];
    }
}
