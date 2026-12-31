<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Дата сравнения отчёта «Баланс» и итоги на неё. */
#[OA\Schema(required: ['date', 'started', 'asset', 'passive'])]
final readonly class BalanceReportCompare
{
    /**
     * @param bool $started учёт на эту дату уже вёлся; иначе итогов нет
     * @param string|null $asset минимальные единицы валюты книги
     */
    public function __construct(
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public bool $started,
        public ?string $asset,
        public ?string $passive,
    ) {
    }
}
