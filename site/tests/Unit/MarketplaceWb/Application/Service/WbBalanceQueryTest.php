<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceWb\Application\Service;

use App\MarketplaceWb\Application\Service\WbBalanceQuery;
use PHPUnit\Framework\TestCase;

final class WbBalanceQueryTest extends TestCase
{
    public function testSnapshotReadsNumbersAndNumericStrings(): void
    {
        $s = WbBalanceQuery::snapshot('2026-12-19', ['schema' => 'wb-balance-v1', 'fetched_at' => '2026-12-19T18:00:05Z',
            'balance' => ['currency' => 'RUB', 'current' => 12345.675, 'for_withdraw' => '100.10']]);

        self::assertNotNull($s);
        self::assertSame('2026-12-19', $s->date->format('Y-m-d'));
        self::assertSame('2026-12-19 21:00', $s->fetchedAt->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d H:i'));
        self::assertSame(1234568, $s->currentMinor);
        self::assertSame(10010, $s->forWithdrawMinor);
        self::assertSame('RUB', $s->currency);
    }

    public function testSnapshotWithoutWithdrawOrCurrencyKeepsBalance(): void
    {
        $s = WbBalanceQuery::snapshot('2026-12-19', ['fetched_at' => '2026-12-19T18:00:00Z', 'balance' => ['current' => -5]]);

        self::assertNotNull($s);
        self::assertSame(-500, $s->currentMinor);
        self::assertNull($s->forWithdrawMinor);
        self::assertSame('RUB', $s->currency);
    }

    public function testBrokenSnapshotIsSkipped(): void
    {
        foreach ([
            ['fetched_at' => '2026-12-19T18:00:00Z', 'balance' => ['current' => 'n/a']],
            ['fetched_at' => '2026-12-19T18:00:00Z'],
            ['balance' => ['current' => 1]],
        ] as $payload) {
            self::assertNull(WbBalanceQuery::snapshot('2026-12-19', $payload));
        }
        self::assertNull(WbBalanceQuery::snapshot('bad', ['fetched_at' => '2026-12-19T18:00:00Z', 'balance' => ['current' => 1]]));
    }
}
