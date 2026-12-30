<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Service\Accounts;

use App\Cash\Service\Accounts\AccountMasker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountMaskerTest extends TestCase
{
    /** Группы по четыре символа, а не байта: иначе «•» разрезается и строка перестаёт быть UTF-8. */
    #[DataProvider('accounts')]
    public function testMaskIsValidUtf8(mixed $account, ?string $expected): void
    {
        self::assertSame($expected, (new AccountMasker())->mask($account));
    }

    /** @return iterable<string, array{mixed, string|null}> */
    public static function accounts(): iterable
    {
        yield 'расчётный счёт' => ['40802810426140004223', '4080 28•• •••• •••• 4223'];
        yield 'уже с маской' => ['4080 28•••• 4223', '4080 28•• ••42 23'];
        yield 'короткий' => ['1234567', '1234 567'];
        yield 'нет номера' => [null, null];
    }
}
