<?php

declare(strict_types=1);

namespace App\Admin\Application\DTO;

final readonly class AdminUsersFilter
{
    public const TABS = ['all', 'owner', 'user', 'none', 'admin'];

    public function __construct(
        public string $tab,
        public string $search,
        public bool $newOnly,
        public int $page,
        public int $perPage,
    ) {
    }
}
