<?php

declare(strict_types=1);

namespace App\Tests\Unit\Deals;

use App\Deals\Entity\DealItem;
use App\Deals\Enum\DealItemKind;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Service\SaleLines;
use PHPUnit\Framework\TestCase;

final class SaleLinesTest extends TestCase
{
    private function item(): DealItem
    {
        $item = new DealItem('Этап', DealItemKind::SERVICE, '3.00', '40.67', '122.01', 1);
        $item->setPricing('included', 22, '22.00', '10.00');

        return $item;
    }

    public function testRemainderAndCancellation(): void
    {
        $item = $this->item();
        $id = (string) $item->getId();
        $first = SaleLines::split([$item], [], [$id => '1'], []);
        $second = SaleLines::split([$item], [$first], [], [$id => '40.67']);
        $last = SaleLines::split([$item], [$first, $second], [$id => '1'], []);
        self::assertSame('40.67', $first[$id]['gross']);
        self::assertSame('7.33', $first[$id]['vat']);
        self::assertSame('7.34', $second[$id]['vat']);
        self::assertSame('3.34', $second[$id]['planned']);
        self::assertSame($first, SaleLines::split([$item], [$second, $last], [$id => '1'], []));
        $this->expectException(ValidationFailed::class);
        SaleLines::split([$item], [$first, $second, $last], [], [$id => '0.01']);
    }

    public function testPartialServiceByAmount(): void
    {
        $item = $this->item();
        $id = (string) $item->getId();
        $part = SaleLines::split([$item], [], [], [$id => '1.01']);
        $rest = SaleLines::split([$item], [$part], [], [$id => '121']);
        self::assertSame('3.000000000000', bcadd($part[$id]['qty'], $rest[$id]['qty'], 12));
        self::assertSame('22.00', bcadd($part[$id]['vat'], $rest[$id]['vat'], 2));
        self::assertSame('10.00', bcadd($part[$id]['planned'] ?? '', $rest[$id]['planned'] ?? '', 2));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['3.01', null])]
    #[\PHPUnit\Framework\Attributes\TestWith([null, '122.02'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['1', '40.67'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['0', null])]
    #[\PHPUnit\Framework\Attributes\TestWith([null, null])]
    public function testRejectsInvalidSlice(?string $qty, ?string $amount): void
    {
        $item = $this->item();
        $id = (string) $item->getId();
        $this->expectException(ValidationFailed::class);
        SaleLines::split([$item], [], null === $qty ? [] : [$id => $qty], null === $amount ? [] : [$id => $amount]);
    }
}
