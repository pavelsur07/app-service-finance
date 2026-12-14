<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application\DTO;

use App\Cash\Application\DTO\FxRateTable;
use PHPUnit\Framework\TestCase;

final class FxRateTableTest extends TestCase
{
    public function testRateOnIsTheLastRateSetOnOrBeforeTheDate(): void
    {
        // 05.12.2026 — суббота: курс на неё действует до вторника 08.12.
        $table = new FxRateTable(['USD' => ['2026-12-04' => '82.83800000', '2026-12-05' => '83.37820000', '2026-12-08' => '83.25020000']]);

        self::assertSame('83.37820000', $table->rateOn('USD', new \DateTimeImmutable('2026-12-05 23:59:59')));
        self::assertSame('83.37820000', $table->rateOn('USD', new \DateTimeImmutable('2026-12-07')));
        self::assertSame('83.25020000', $table->rateOn('USD', new \DateTimeImmutable('2026-12-08')));
        // Дальше последнего известного курса — он же: новый ещё не установлен.
        self::assertSame('83.25020000', $table->rateOn('USD', new \DateTimeImmutable('2026-12-31')));
    }

    public function testNoRateBeforeTheFirstOneAndForUnknownCurrency(): void
    {
        $table = new FxRateTable(['USD' => ['2026-12-04' => '82.83800000']]);

        self::assertNull($table->rateOn('USD', new \DateTimeImmutable('2026-12-03')));
        self::assertNull($table->rateOn('USDT', new \DateTimeImmutable('2026-12-04')));
    }

    public function testRubleIsAlwaysOne(): void
    {
        self::assertSame('1', (new FxRateTable([]))->rateOn('RUB', new \DateTimeImmutable('2026-12-04')));
    }

    public function testRateDateOnIsTheDayTheRateInForceWasSet(): void
    {
        $table = new FxRateTable(['USD' => ['2026-12-04' => '82.83800000', '2026-12-05' => '83.37820000']]);

        self::assertSame('2026-12-05', $table->rateDateOn('USD', new \DateTimeImmutable('2026-12-07')));
        // Загрузка курсов стоит — отчёт на 31.12 всё ещё считается по курсу от 05.12, и это видно по дате.
        self::assertSame('2026-12-05', $table->rateDateOn('USD', new \DateTimeImmutable('2026-12-31')));
        self::assertNull($table->rateDateOn('USD', new \DateTimeImmutable('2026-12-03')));
        self::assertNull($table->rateDateOn('RUB', new \DateTimeImmutable('2026-12-07')));
    }
}
