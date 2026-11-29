<?php

declare(strict_types=1);

namespace App\Admin\Application\DTO;

final readonly class AdminUserListItem
{
    /** @param list<string> $roles */
    public function __construct(
        public string $id,
        public string $email,
        public \DateTimeImmutable $createdAt,
        public array $roles,
    ) {
    }
}
