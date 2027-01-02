<?php

declare(strict_types=1);

namespace App\Finance\Application\DTO;

/** Статья ОПиУ, строки которой начисляются: входит в прибыль и не относится к себестоимости. */
final readonly class AccrualCategory
{
    public function __construct(
        public string $id,
        public ?string $code,
        public string $name,
    ) {
    }
}
