<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Операция, которую надо разобрать. */
#[OA\Schema(required: ['id', 'text'])]
final readonly class BalanceCashIssue
{
    public function __construct(
        public string $id,
        public string $text,
    ) {
    }

    /**
     * @param array<string, string> $issues операция => дата и причина
     *
     * @return list<self>
     */
    public static function listOf(array $issues): array
    {
        return array_map(static fn (string $id, string $text): self => new self($id, $text), array_keys($issues), array_values($issues));
    }
}
