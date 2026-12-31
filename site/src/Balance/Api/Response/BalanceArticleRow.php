<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use App\Balance\Enum\BalanceCategoryType;
use OpenApi\Attributes as OA;

/** Статья баланса — узел дерева счетов. */
final readonly class BalanceArticleRow
{
    /** @param string $path полный путь через « / » */
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $name,
        public string $path,
        #[OA\Property(type: 'string', enum: BalanceCategoryType::class)]
        public string $type,
        #[OA\Property(type: 'string', enum: ['group', 'article'])]
        public string $kind,
        public bool $archived,
    ) {
    }

    /** @param array<string, mixed> $row строка `LedgerQuery::categories()` */
    public static function of(array $row): self
    {
        return new self(
            (string) $row['id'],
            null === $row['parent_id'] ? null : (string) $row['parent_id'],
            (string) $row['name'],
            (string) $row['path_name'],
            (string) $row['type'],
            (string) $row['kind'],
            (bool) $row['is_archived'],
        );
    }
}
