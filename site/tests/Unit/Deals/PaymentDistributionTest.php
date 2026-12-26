<?php

declare(strict_types=1);

namespace App\Tests\Unit\Deals;

use App\Deals\Exception\ValidationFailed;
use App\Deals\Service\PaymentDistribution;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PaymentDistributionTest extends TestCase
{
    private const A = '019a1340-aeb5-7182-b470-ec7d4fde46a8';
    private const B = '019a1340-aeb5-7182-b470-ec7d4fde46a9';

    public function testExactTotalAndStableRetry(): void
    {
        $split = new PaymentDistribution([self::A => '59999.99', self::B => '0.01'], [self::A => '40000']);
        self::assertSame('100000.00', $split->total->toDecimalString());
        self::assertEquals($split, new PaymentDistribution([self::B => '0.01', self::A => '59999.99'], [self::A => '40000.00']));
    }

    #[TestWith(['0'])]
    #[TestWith(['1.001'])]
    #[TestWith(['-1'])]
    #[TestWith(['1e3'])]
    #[TestWith(['1,00'])]
    public function testInvalidAmount(string $amount): void
    {
        $this->expectException(ValidationFailed::class);
        new PaymentDistribution([], [self::A => $amount]);
    }

    public function testNoImplicitAssignment(): void
    {
        $this->expectException(ValidationFailed::class);
        new PaymentDistribution([], []);
    }

    public function testDuplicateTarget(): void
    {
        $this->expectException(ValidationFailed::class);
        new PaymentDistribution([self::A => '1', strtoupper(self::A) => '1'], []);
    }
}
