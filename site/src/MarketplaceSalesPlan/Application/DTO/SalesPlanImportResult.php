<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

/**
 * Итог предпросмотра (`applied = false`) или применения файла плана.
 * `changes` — ячейки, которые запишутся: новые, изменённые, удаляемые (количество 0); `old*` — значения
 * ячейки до записи (`null` у новой).
 */
final readonly class SalesPlanImportResult
{
    /** Вид изменения → подпись счётчика в предпросмотре. */
    public const array KINDS = ['new' => 'Новых дней', 'changed' => 'Изменённых', 'deleted' => 'Удаляемых'];

    /**
     * @param list<array{row: int, listingId: string, name: string, date: string, qty: int, amountMinor: int, costMinor: int, kind: string, oldQty: ?int, oldAmountMinor: ?int, oldCostMinor: ?int}> $changes
     * @param list<array{row: int, message: string}> $errors
     */
    public function __construct(
        public array $changes,
        public int $unchanged,
        public array $errors,
        public string $fingerprint,
        public bool $applied,
    ) {
    }

    public function count(string $kind): int
    {
        return \count(array_filter($this->changes, static fn (array $change): bool => $kind === $change['kind']));
    }

    public function isEmpty(): bool
    {
        return [] === $this->changes;
    }
}
