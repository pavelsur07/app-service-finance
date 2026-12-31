<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use App\Balance\Application\SyncOverview;
use OpenApi\Attributes as OA;

/**
 * Состояние автопроведения для отчёта «Баланс».
 *
 * @phpstan-import-type Summary from SyncOverview
 */
#[OA\Schema(required: ['connected', 'pending', 'issues', 'oldSnapshots', 'oldSnapshotDate', 'checked'])]
final readonly class BalanceReportSync
{
    /**
     * @param int $oldSnapshots складов с остатками за более раннюю дату
     * @param string|null $oldSnapshotDate эта дата, если она у них одна
     * @param string $checked время проверки по Москве, `ЧЧ:ММ`
     */
    public function __construct(
        public bool $connected,
        public int $pending,
        public int $issues,
        public int $oldSnapshots,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public ?string $oldSnapshotDate,
        public string $checked,
    ) {
    }

    /** @param Summary $summary */
    public static function of(array $summary, string $date): self
    {
        $dates = [];
        foreach ($summary['stores'] as $store) {
            if ('posted' === $store->status && $store->date !== $date) {
                $dates[] = $store->date;
            }
        }
        $dates = array_unique($dates);

        return new self($summary['connected'], $summary['pending'], $summary['issues'], $summary['oldSnapshots'], 1 === \count($dates) ? $dates[0] : null, substr($summary['checked'], 0, 5));
    }
}
