<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Domain\Policy;

use App\Cash\Domain\Policy\CardPurchasePayeePolicy;
use App\Cash\Enum\Transaction\CashDirection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CardPurchasePayeePolicyTest extends TestCase
{
    private const ALFA = 'Расчеты через ТУ 3311797433117974\RU\Innopolis\TIMEWEB CLOUD по чеку 22.11.26,28N84S по карте 220015++++++5947. MCC7372';

    public function testTochkaCardEvidenceAndBankStandInUseTheSameSpacing(): void
    {
        $purpose = 'Покупка товара ( Терминал: "STAMBUL SHAURMA", RU, дата операции:16/11/2026 15:20';
        $policy = new CardPurchasePayeePolicy();

        self::assertSame('STAMBUL SHAURMA', $policy->extract($purpose, CashDirection::OUTFLOW)['merchant'] ?? null);
        self::assertTrue($policy->isBankStandIn($purpose, 'ООО «Банк Точка»'));
    }

    /** @param array{merchant: ?string, mcc: ?string, terminalId: ?string, kind: string}|null $expected */
    #[DataProvider('cardEvidence')]
    public function testExtractsOnlySupportedEvidence(?string $purpose, CashDirection $direction, ?array $expected): void
    {
        self::assertSame($expected, (new CardPurchasePayeePolicy())->extract($purpose, $direction));
    }

    /** @return iterable<string, array{?string, CashDirection, ?array{merchant: ?string, mcc: ?string, terminalId: ?string, kind: string}}> */
    public static function cardEvidence(): iterable
    {
        yield 'alfa purchase with terminal and MCC' => [self::ALFA, CashDirection::OUTFLOW, [
            'merchant' => 'TIMEWEB CLOUD', 'mcc' => '7372', 'terminalId' => '3311797433117974', 'kind' => 'PURCHASE',
        ]];
        yield 'alfa purchase with missing MCC and terminal' => ['Расчёты через ТУ RU\MOSKVA\REG RU по чеку 25.11.26 по карте 220015++++++5947', CashDirection::OUTFLOW, [
            'merchant' => 'REG RU', 'mcc' => null, 'terminalId' => null, 'kind' => 'PURCHASE',
        ]];
        yield 'alfa inflow does not prove a refund' => [self::ALFA, CashDirection::INFLOW, null];
        yield 'alfa does not capture an MCC prefix of a longer token' => [self::ALFA.'A', CashDirection::OUTFLOW, [
            'merchant' => 'TIMEWEB CLOUD', 'mcc' => null, 'terminalId' => '3311797433117974', 'kind' => 'PURCHASE',
        ]];
        yield 'tbank card label without a mask is not evidence' => [
            'Отражение операции оплаты по карте отклонено',
            CashDirection::OUTFLOW,
            null,
        ];
        yield 'tbank does not accept a prefix of a mask token' => [
            'Возврат операции оплаты по карте номер 2200...5448A DNS 8142 Krasnodar RUS. Договор 5012345678',
            CashDirection::INFLOW,
            null,
        ];
        yield 'tbank refund with a full descriptor' => [
            'Возврат операции оплаты по карте номер 2200...5448 DNS 8142 Krasnodar RUS. Договор 5012345678',
            CashDirection::INFLOW,
            ['merchant' => 'DNS 8142 Krasnodar', 'mcc' => null, 'terminalId' => null, 'kind' => 'REFUND'],
        ];
        yield 'tbank without a descriptor delimiter' => [
            'Отражение операции оплаты по карте номер 2200...5448 DNS',
            CashDirection::OUTFLOW,
            ['merchant' => null, 'mcc' => null, 'terminalId' => null, 'kind' => 'PURCHASE'],
        ];
        yield 'sber without a reliable merchant boundary' => [
            'Покупка PURCHASE_CB в ТУ Сбербанка LS AVTODOR MOSCOW RUS по карте MIR 220220B521C40875 за 2026-11-26.',
            CashDirection::OUTFLOW,
            ['merchant' => null, 'mcc' => null, 'terminalId' => null, 'kind' => 'PURCHASE'],
        ];
        yield 'tochka quoted merchant' => [
            'Покупка товара(Терминал:"STAMBUL SHAURMA",UL.MEChNIKOVA, D.150,ROSTOV-NA-DON,RU,дата операции:16/11/2026 15:20',
            CashDirection::OUTFLOW,
            ['merchant' => 'STAMBUL SHAURMA', 'mcc' => null, 'terminalId' => null, 'kind' => 'PURCHASE'],
        ];
        yield 'fee mentioning card payment' => ['Комиссия за проведение операции оплаты по карте номер 2200...5448', CashDirection::OUTFLOW, null];
        yield 'missing purpose' => [null, CashDirection::OUTFLOW, null];
    }

    #[DataProvider('cardPurchases')]
    public function testBankNamedAsPayeeOfCardPurchaseIsStandIn(string $purpose, string $payeeName): void
    {
        self::assertTrue((new CardPurchasePayeePolicy())->isBankStandIn($purpose, $payeeName));
    }

    /** @return iterable<string, array{string, string}> */
    public static function cardPurchases(): iterable
    {
        yield 'Альфа' => [self::ALFA, 'АО "Альфа-Банк"'];
        yield 'Альфа без номера терминала' => ['Расчеты через ТУ RU\MOSKVA\REG RU по чеку 25.11.26,6XA3ZF по карте 220015++++++5947. MCC7372', 'АО "АЛЬФА-БАНК"'];
        yield 'Альфа через ё' => ['Расчёты через ТУ RU\MOSKVA\REG RU по чеку 25.11.26 по карте 220015++++++5947', 'АО "Альфа-Банк"'];
        yield 'ТБанк' => ['Отражение операции оплаты по карте номер 2200...5448 PYATEROCHKA 23550 Krasnodar RUS. Договор 5012345678', 'АО "ТБанк"'];
        yield 'ТБанк, возврат' => ['Возврат операции оплаты по карте номер 2200...5448 DNS 8142 Krasnodar RUS. Договор 5012345678', 'АО "ТБанк"'];
        yield 'Сбер' => ['Покупка PURCHASE_CB в ТУ Сбербанка LS AVTODOR MOSCOW RUS по карте MIR 220220B521C40875 за 2026-11-26.', 'Ростовское отделение №5221 ПАО Сбербанк'];
        yield 'Точка' => ['Покупка товара(Терминал:"STAMBUL SHAURMA",UL.MEChNIKOVA, D.150,ROSTOV-NA-DON,RU,дата операции:16/11/2026 15:20', 'ООО "Банк Точка"'];
        yield 'двойной пробел в назначении' => ['Отражение операции  оплаты по  карте номер 2200...5448 DNS', 'АО "ТБанк"'];
        yield 'неразрывный пробел и перенос строки в назначении' => ["Расчеты\u{00A0}через ТУ RU\\MOSKVA\\REG RU\nпо\u{00A0}карте 220015++++++5947", 'АО "Альфа-Банк"'];
        yield 'название банка в родительном падеже' => [self::ALFA, 'Филиал "Центральный" Банка ВТБ (ПАО)'];
    }

    #[DataProvider('otherOperations')]
    public function testOtherOperationsKeepTheirPayee(?string $purpose, ?string $payeeName): void
    {
        self::assertFalse((new CardPurchasePayeePolicy())->isBankStandIn($purpose, $payeeName));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function otherOperations(): iterable
    {
        yield 'комиссия за карту' => ['Комиссия за обслуживание карты 220015++++++5947 за ноябрь', 'АО "Альфа-Банк"'];
        yield 'комиссия с упоминанием операции оплаты по карте' => ['Комиссия за проведение операции оплаты по карте номер 2200...5448', 'АО "ТБанк"'];
        yield 'комиссия за переводы' => ['Комиссия за осуществление переводов по счёту', 'ООО "Банк Точка"'];
        yield 'проценты' => ['Выплата процентов по накопительному счёту', 'АО "ТБанк"'];
        yield 'перевод по номеру телефона' => ['Перевод по номеру телефона +7 900 000-00-00', 'АО "ТБанк"'];
        yield 'обычная платёжка поставщику' => ['Оплата по счёту 15 от 01.11.2026 за хостинг', 'ООО "ТАЙМВЭБ.КЛАУД"'];
        yield 'оплата картой, получатель — продавец' => [self::ALFA, 'ООО "ТАЙМВЭБ.КЛАУД"'];
        yield 'оплата картой, в названии продавца «банк» — часть слова' => [self::ALFA, 'ООО "Банкет-Холл"'];
        yield 'оплата картой, латинское слово с bank внутри' => [self::ALFA, 'BANKETNY DVOR LLC'];
        yield 'оплата картой, латинское название продавца на bank' => [self::ALFA, 'POWERBANK LLC'];
        yield 'оплата картой, получатель не указан' => [self::ALFA, null];
        yield 'пустое назначение' => ['', 'АО "Альфа-Банк"'];
        yield 'нет назначения' => [null, 'АО "Альфа-Банк"'];
    }
}
