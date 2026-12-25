<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Строка файла отметок самовыкупа как текст; номер строки — как в Excel. */
final readonly class SelfBuyoutFileRow
{
    public function __construct(
        public int $rowNumber,
        public string $date,
        public string $article,
        public string $quantity,
        public string $channel = '',
        public string $agentFee = '',
        public string $goodsReturned = '',
        public string $salePrice = '',
    ) {
    }
}
