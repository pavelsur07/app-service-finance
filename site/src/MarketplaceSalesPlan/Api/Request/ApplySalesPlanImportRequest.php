<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Request;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** «Применить» предпросмотр файла плана: строки и отпечаток — ровно те, что вернул предпросмотр. */
final readonly class ApplySalesPlanImportRequest
{
    public function __construct(
        #[OA\Property(description: 'Поле rows предпросмотра без изменений')]
        #[Assert\NotBlank]
        public string $rows = '',
        #[Assert\NotBlank]
        public string $fingerprint = '',
    ) {
    }

    /**
     * @return list<SalesPlanFileRow>
     */
    public function fileRows(): array
    {
        try {
            $data = json_decode($this->rows, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!\is_array($data) || !array_is_list($data)) {
            throw new InvalidSalesPlanException('Данные предпросмотра повреждены. Загрузите файл заново.');
        }

        $rows = [];
        foreach ($data as $row) {
            if (!\is_array($row) || !array_is_list($row) || 6 !== \count($row) || !\is_int($row[0])
                || 5 !== \count(array_filter(\array_slice($row, 1), \is_string(...)))) {
                throw new InvalidSalesPlanException('Данные предпросмотра повреждены. Загрузите файл заново.');
            }
            /* @var array{int, string, string, string, string, string} $row */
            $rows[] = new SalesPlanFileRow(...$row);
        }

        return $rows;
    }

    /**
     * @param list<SalesPlanFileRow> $rows
     */
    public static function encode(array $rows): string
    {
        return json_encode(
            array_map(static fn (SalesPlanFileRow $row): array => [$row->rowNumber, $row->listingId, $row->date, $row->qty, $row->check, $row->unitCost], $rows),
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE,
        );
    }
}
