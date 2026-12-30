<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Api\Request\CashFileImportMapping;
use App\Cash\Entity\Import\CashFileImportProfile;
use App\Cash\Exception\InvalidCashFileMappingException;
use App\Cash\Http\CashFileImportPage;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashFileImportMappingResponse', required: ['import_key', 'file_name', 'account_name', 'columns', 'rows', 'mapping', 'profiles'], properties: [
    new OA\Property(property: 'import_key', type: 'string'),
    new OA\Property(property: 'file_name', type: 'string'),
    new OA\Property(property: 'account_name', type: 'string'),
    new OA\Property(property: 'columns', description: 'Заголовки файла; пустой — «Колонка N»', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'rows', description: 'Первые строки файла', type: 'array', items: new OA\Items(type: 'array', items: new OA\Items(type: 'string', nullable: true))),
    new OA\Property(property: 'mapping', ref: new Model(type: CashFileImportMapping::class)),
    new OA\Property(property: 'profiles', type: 'array', items: new OA\Items(required: ['id', 'name', 'mapping'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'mapping', description: 'null — колонки профиля повреждены, применить нельзя', oneOf: [new OA\Schema(ref: new Model(type: CashFileImportMapping::class))], nullable: true),
    ], type: 'object')),
])]
final readonly class CashFileImportMappingResponse
{
    /**
     * @param list<string|null> $headers
     * @param list<list<string|null>> $rows
     * @param array<string, string|null> $mapping
     * @param list<CashFileImportProfile> $profiles
     */
    public function __construct(
        private CashFileImportPage $page,
        private string $importKey,
        private string $fileName,
        private string $accountName,
        private array $headers,
        private array $rows,
        private array $mapping,
        private array $profiles,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $columns = [];
        foreach ($this->headers as $index => $header) {
            $columns[] = null === $header || '' === $header ? 'Колонка '.($index + 1) : $header;
        }

        return [
            'import_key' => $this->importKey,
            'file_name' => $this->fileName,
            'account_name' => $this->accountName,
            'columns' => $columns,
            'rows' => $this->rows,
            'mapping' => $this->mapping,
            'profiles' => array_map(fn (CashFileImportProfile $profile): array => [
                'id' => (string) $profile->getId(),
                'name' => $profile->getName(),
                'mapping' => $this->profileMapping($profile),
            ], $this->profiles),
        ];
    }

    /** @return array<string, string|null>|null */
    private function profileMapping(CashFileImportProfile $profile): ?array
    {
        try {
            return $this->page->mapping($profile->getMapping());
        } catch (InvalidCashFileMappingException) {
            return null;
        }
    }
}
