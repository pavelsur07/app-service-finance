<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Import\CashFileImportProfile;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashFileImportProfileListResponse', required: ['items', 'total', 'page', 'limit'], properties: [
    new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: CashFileImportProfileResponse::class))),
    new OA\Property(property: 'total', type: 'integer'),
    new OA\Property(property: 'page', type: 'integer'),
    new OA\Property(property: 'limit', type: 'integer'),
])]
final readonly class CashFileImportProfileListResponse
{
    /** @param list<CashFileImportProfile> $profiles */
    public function __construct(private array $profiles, private int $total, private int $page, private int $limit)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (CashFileImportProfile $profile): array => (new CashFileImportProfileResponse($profile))->toArray(), $this->profiles),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}
