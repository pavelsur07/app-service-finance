<?php

declare(strict_types=1);

namespace App\OneC\Message;

final readonly class ImportPackage
{
    public function __construct(public string $companyId, public string $connectionId, public string $packageId, public bool $reprocess = false)
    {
    }
}
