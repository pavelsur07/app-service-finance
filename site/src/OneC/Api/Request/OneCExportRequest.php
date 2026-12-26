<?php

declare(strict_types=1);

namespace App\OneC\Api\Request;

/** Галочка «Загружать» организации. */
final readonly class OneCExportRequest
{
    public function __construct(public bool $allowed)
    {
    }
}
