<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Счёт в сверке. Суммы в минимальных единицах, null — нет связи. */
#[OA\Schema(required: ['name', 'opening', 'initial', 'expected', 'actual', 'difference', 'reference', 'opened', 'entry', 'entered'])]
final readonly class BalanceCashReconciledAccount
{
    /**
     * @param string|null $opening ДДС на начало учёта; null — счёта нет в ДДС
     * @param string|null $initial баланс на начало учёта
     * @param string|null $expected ДДС на дату
     * @param string|null $actual баланс на дату
     * @param string|null $reference точное основание ручного ввода остатка: счёт начат позже книги
     * @param string|null $opened дата начального остатка счёта
     * @param string|null $entry сумма ручного ввода
     * @param bool $entered остаток уже введён или вводить его не нужно
     */
    public function __construct(
        public string $name,
        public ?string $opening,
        public ?string $initial,
        public ?string $expected,
        public ?string $actual,
        public ?string $difference,
        public ?string $reference,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public ?string $opened,
        public ?string $entry,
        public bool $entered,
    ) {
    }
}
