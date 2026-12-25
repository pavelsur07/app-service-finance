<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payroll;

use App\Payroll\Domain\PayrollCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayrollCalculatorTest extends TestCase
{
    public function testAggregationAndSeparateBonus(): void
    {
        $row = ['category' => 'c', 'center' => '', 'fixed' => '100000', 'bonus' => '20000', 'shares' => ['a' => '60', 'b' => '40'], 'bonuses' => []];
        $other = $row;
        $other['bonuses'] = ['a' => '20000'];
        $result = (new PayrollCalculator())->calculate([$row, $other]);
        self::assertSame('240000.00', $result['total']);
        self::assertSame(['120000.00', '80000.00', '32000.00', '8000.00'], array_column($result['operations'], 'amount'));
    }

    public function testRemainderAndUnassigned(): void
    {
        $row = ['category' => 'c', 'center' => '', 'fixed' => '0.02', 'bonus' => '0', 'shares' => ['a' => '25', 'b' => '25', 'c' => '25', 'd' => '25'], 'bonuses' => []];
        $result = (new PayrollCalculator())->calculate([$row]);
        self::assertSame(['0.01', '0.01'], array_column($result['operations'], 'amount'));
        $row['shares'] = ['' => '100'];
        self::assertSame('0.02', (new PayrollCalculator())->calculate([$row])['total']);
    }

    #[DataProvider('invalid')]
    public function testInvalid(string $field, mixed $value): void
    {
        $row = ['category' => 'c', 'center' => '', 'fixed' => '10', 'bonus' => '2', 'shares' => ['a' => '100'], 'bonuses' => []];
        $row[$field] = $value;
        $this->expectException(\DomainException::class);
        (new PayrollCalculator())->calculate([$row]);
    }

    public static function invalid(): iterable
    {
        yield ['fixed', '-1'];
        yield ['bonus', '1.001'];
        yield ['shares', ['a' => '99.99']];
        yield ['shares', []];
        yield ['bonuses', ['a' => '1']];
    }
}
