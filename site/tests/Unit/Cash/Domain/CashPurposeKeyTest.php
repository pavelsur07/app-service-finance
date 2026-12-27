<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Domain;

use App\Cash\Domain\Policy\CashPurposeKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CashPurposeKeyTest extends TestCase
{
    #[DataProvider('samePurpose')]
    public function testPaymentDetailsDoNotSplitTheGroup(string $left, string $right): void
    {
        self::assertNotNull(CashPurposeKey::of($left));
        self::assertSame(CashPurposeKey::of($left), CashPurposeKey::of($right));
    }

    /** @return iterable<string, array{string, string}> */
    public static function samePurpose(): iterable
    {
        yield 'номер счёта' => ['Яндекс · реклама, счёт 101', 'Яндекс · реклама, счет 102'];
        yield 'номер и дата счёта' => ['Реклама по счету № А-15 от 01.12.2026', 'Реклама по счету № А-16 от 02.12.26 г.'];
        yield 'регистр и пробелы' => ['Аренда  склада', 'аренда склада'];
        yield 'платёжное поручение' => ['Аренда п/п 12', 'Аренда п/п № 13'];
    }

    #[DataProvider('differentPurpose')]
    public function testMeaningfulWordsSplitTheGroup(string $left, string $right): void
    {
        self::assertNotSame(CashPurposeKey::of($left), CashPurposeKey::of($right));
    }

    /** @return iterable<string, array{string, string}> */
    public static function differentPurpose(): iterable
    {
        yield 'другая услуга' => ['Яндекс · реклама, счёт 101', 'Яндекс · облачный сервис'];
        yield 'возврат' => ['Комиссия банка', 'Возврат комиссии банка'];
        yield 'проценты и основной долг' => ['Проценты по кредиту', 'Основной долг по кредиту'];
        yield 'номер договора' => ['Оплата по договору № 125', 'Оплата по договору № 1250'];
        yield 'договор рядом со счётом' => ['Договор 7, счёт 1', 'Договор 8, счёт 1'];
    }

    public function testNoStableTextGivesNoKey(): void
    {
        self::assertNull(CashPurposeKey::of(null));
        self::assertNull(CashPurposeKey::of(' — '));
        self::assertNull(CashPurposeKey::of('Счёт 101 от 01.12.2026'));
        self::assertNull(CashPurposeKey::of('123456'));
    }
}
