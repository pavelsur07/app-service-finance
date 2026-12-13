<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Application\LinkAccountsAction;
use App\Company\Application\ManageAccountAction;

final readonly class AccountAdminFacade
{
    public function __construct(private ManageAccountAction $manage, private LinkAccountsAction $link)
    {
    }

    public function change(string $id, string $mode, string $actor, int $version, ?string $name, string $reason): bool
    {
        return ($this->manage)($id, $mode, $actor, $version, $name, $reason);
    }

    /** @return array<string,mixed> */
    public function links(): array
    {
        return $this->link->report();
    }

    public function link(int $count, string $snapshot, string $actor): ?int
    {
        return ($this->link)($count, $snapshot, $actor);
    }
}
