<?php

declare(strict_types=1);

namespace App\Admin\Application\DTO;

final readonly class AdminUsersPage
{
    /**
     * @param list<AdminUserListItem> $users
     * @param array{all: int, owner: int, user: int, none: int, admin: int} $counts
     */
    public function __construct(
        public array $users,
        public array $counts,
        public int $total,
        public int $new,
    ) {
    }
}
