<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Api;

use App\Balance\Api\Response\BalanceReportSync;
use App\MoySklad\Application\DTO\StoreSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BalanceReportSyncTest extends TestCase
{
    /** @param list<StoreSync> $stores */
    #[DataProvider('stores')]
    public function testOldSnapshotDateIsShownOnlyWhenItIsTheSame(?string $expected, array $stores): void
    {
        $sync = BalanceReportSync::of([
            'cash' => ['enabled' => true, 'counts' => ['posted' => 0, 'queued' => 0, 'processing' => 0, 'setup' => 0, 'error' => 0], 'items' => []],
            'stores' => $stores, 'pending' => 1, 'issues' => 2, 'oldSnapshots' => count($stores), 'connected' => true, 'checked' => '09:57:31',
        ], '2026-12-31');

        self::assertSame([$expected, 1, 2, '09:57'], [$sync->oldSnapshotDate, $sync->pending, $sync->issues, $sync->checked]);
    }

    /** @return iterable<string, array{string|null, list<StoreSync>}> */
    public static function stores(): iterable
    {
        yield 'складов нет' => [null, []];
        yield 'остатки за дату отчёта' => [null, [self::store('2026-12-31')]];
        yield 'одна дата у двух складов' => ['2026-12-29', [self::store('2026-12-29'), self::store('2026-12-29'), self::store('2026-12-31')]];
        yield 'разные даты' => [null, [self::store('2026-12-28'), self::store('2026-12-29')]];
        yield 'выключенный склад не учитывается' => ['2026-12-29', [self::store('2026-12-01', false), self::store('2026-12-29')]];
    }

    private static function store(string $date, bool $enabled = true): StoreSync
    {
        return StoreSync::from([
            'id' => 'c', 'name' => 'МойСклад', 'is_active' => true, 'enabled' => $enabled, 'snapshot' => 's', 'state' => 'completed', 'date' => $date, 'run' => 'posted',
            'attempts' => 1, 'error_reason' => null, 'recent' => true, 'stale' => false, 'linked' => true, 'missing' => false, 'other_failures' => false,
        ]);
    }
}
