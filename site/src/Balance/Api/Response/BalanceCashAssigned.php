<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Итог назначения счёта. */
#[OA\Schema(required: ['revision', 'enabled', 'queued', 'past', 'undoable'])]
final readonly class BalanceCashAssigned
{
    /**
     * @param int $queued операций в очереди на проведение
     * @param int $past прошлых операций: их передают в «Сверке»
     * @param bool $undoable назначение можно снять тем же запросом без счёта
     */
    public function __construct(
        public int $revision,
        public bool $enabled,
        public int $queued,
        public int $past,
        public bool $undoable,
    ) {
    }
}
