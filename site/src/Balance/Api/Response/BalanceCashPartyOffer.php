<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Предложенное исключение: выплаты площадки, контрагент найден по ИНН. */
#[OA\Schema(required: ['key', 'name', 'accountId'])]
final readonly class BalanceCashPartyOffer
{
    /**
     * @param string $key ключ правила `party:…`
     * @param string $name статья и контрагент
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $accountId,
    ) {
    }
}
