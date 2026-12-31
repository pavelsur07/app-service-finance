<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Domain\Policy;

use App\Balance\Domain\Policy\LedgerAmount;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LedgerAmountTest extends TestCase
{
    #[TestWith(['1500', 'JPY', '1500'])]
    #[TestWith(['-1500', 'JPY', '-1500'])]
    #[TestWith(['1234.56', 'RUB', '123456'])]
    #[TestWith(['-0.05', 'RUB', '-5'])]
    #[TestWith(['0.00', 'RUB', '0'])]
    public function testSignedAmountIsInMinorUnitsOfItsCurrency(string $decimal, string $currency, string $minor): void
    {
        self::assertSame($minor, LedgerAmount::signedMinor($decimal, $currency));
    }
}
