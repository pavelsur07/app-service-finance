<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Domain\Policy;

use App\Balance\Application\DTO\BalancePostingAccount;
use App\Balance\Domain\Policy\AccrualPosting;
use App\Balance\Exception\BalanceLedgerException;
use App\Finance\Application\DTO\AccrualDocument;
use App\Finance\Application\DTO\AccrualLine;
use App\Finance\Enum\PLDocumentSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccrualPostingTest extends TestCase
{
    private const array RULES = [
        'accrual:category:salary' => 'payroll',
        'accrual:category:rent' => 'services',
        'accrual:category:sales' => 'advances',
        'accrual:source:marketplace_wb' => 'wb',
    ];

    public function testExpenseLowersProfitAndRaisesTheDebt(): void
    {
        self::assertSame([
            ['accountId' => 'payroll', 'direction' => 'increase', 'amount' => '100.00'],
            ['accountId' => 'retained', 'direction' => 'decrease', 'amount' => '100.00'],
        ], $this->lines([$this->line('salary', '-100.00')]));
    }

    public function testMarketplaceDocumentIsCollectedOnItsReceivable(): void
    {
        self::assertSame([
            ['accountId' => 'wb', 'direction' => 'increase', 'amount' => '700.00'],
            ['accountId' => 'retained', 'direction' => 'increase', 'amount' => '700.00'],
        ], $this->lines([$this->line('sales', '1000.00'), $this->line('rent', '-300.00')], source: PLDocumentSource::MARKETPLACE_WB));
    }

    public function testLinkedPaymentAccountWinsOverTheCategoryRule(): void
    {
        self::assertSame('supplier', $this->lines([$this->line('rent', '-5.00')], payment: ['supplier' => '-9.00'])[0]['accountId']);
        self::assertSame('services', $this->lines([$this->line('rent', '-5.00')], payment: ['supplier' => '-4.00', 'services' => '-5.00'])[0]['accountId']);
    }

    public function testReferenceAndCostLinesAreLeftOut(): void
    {
        $lines = [$this->line('sales', '10.00'), $this->line('spp', '9.00', inProfit: false), $this->line('cost', '-4.00', cost: true)];

        self::assertSame('10.00', $this->lines($lines)[0]['amount']);
        self::assertSame('-4.00', AccrualPosting::excludedCost($this->document($lines)));
    }

    public function testDocumentWithoutEffectHasNoPosting(): void
    {
        self::assertSame([], $this->lines([$this->line('rent', '-5.00'), $this->line('rent', '5.00')]));
        self::assertSame([], $this->lines([$this->line('cost', '-5.00', cost: true)]));
    }

    public function testEqualOppositeAccountsStillMoveTheDebt(): void
    {
        self::assertSame([
            ['accountId' => 'payroll', 'direction' => 'increase', 'amount' => '5.00'],
            ['accountId' => 'services', 'direction' => 'decrease', 'amount' => '5.00'],
        ], $this->lines([$this->line('salary', '-5.00'), $this->line('rent', '5.00')]));
    }

    /** @param array<string, string>|null $payment */
    #[DataProvider('rejected')]
    public function testWholeDocumentWaitsForReview(AccrualDocument $document, ?array $payment, string $message): void
    {
        $this->expectException(BalanceLedgerException::class);
        $this->expectExceptionMessage($message);
        AccrualPosting::calculate($document, self::RULES, self::accounts(), self::accounts()['retained'], $payment);
    }

    /** @return iterable<string, array{AccrualDocument, array<string, string>|null, string}> */
    public static function rejected(): iterable
    {
        $rent = new AccrualLine('rent', null, 'Аренда', '-5.00', true, false);
        yield 'нет правила одной строки' => [new AccrualDocument('d', '2026-10-01', null, null, null, [$rent, new AccrualLine('new', null, 'Новая', '-1.00', true, false)]), null, 'Выберите счёт расчётов для статьи «Новая».'];
        yield 'оплата не разобрана' => [new AccrualDocument('d', '2026-10-01', null, 'cash', null, [$rent]), [], 'Сначала назначьте счёт связанной оплате.'];
        yield 'оплата на других счетах' => [new AccrualDocument('d', '2026-10-01', null, 'cash', null, [$rent]), ['supplier' => '-3.00', 'wb' => '-2.00'], 'Оплата разнесена на разные счета.'];
        yield 'строка больше своей части оплаты' => [new AccrualDocument('d', '2026-10-01', null, 'cash', null, [$rent]), ['services' => '-3.00', 'payroll' => '-2.00'], 'Суммы документа должны совпасть с частями оплаты.'];
        yield 'сделка' => [new AccrualDocument('d', '2026-10-01', PLDocumentSource::DEALS, null, null, [$rent], 'Реализация по сделке проводится вручную.'), null, 'Реализация по сделке проводится вручную.'];
        yield 'причина ОПиУ' => [new AccrualDocument('d', '2026-10-01', null, null, 'Нет статьи.', []), null, 'Нет статьи.'];
    }

    /**
     * @param list<AccrualLine> $lines
     * @param array<string, string>|null $payment
     *
     * @return list<array{accountId:string,direction:string,amount:string}>
     */
    private function lines(array $lines, ?PLDocumentSource $source = null, ?array $payment = null): array
    {
        return AccrualPosting::calculate($this->document($lines, $source), self::RULES, self::accounts(), self::accounts()['retained'], $payment);
    }

    /** @param list<AccrualLine> $lines */
    private function document(array $lines, ?PLDocumentSource $source = null): AccrualDocument
    {
        return new AccrualDocument('document', '2026-10-31', $source, null, null, $lines);
    }

    private function line(string $category, string $effect, bool $inProfit = true, bool $cost = false): AccrualLine
    {
        return new AccrualLine($category, null, $category, $effect, $inProfit, $cost);
    }

    /** @return array<string, BalancePostingAccount> */
    private static function accounts(): array
    {
        $accounts = [];
        foreach (['payroll' => false, 'services' => false, 'advances' => false, 'retained' => false, 'wb' => true, 'supplier' => true] as $id => $asset) {
            $accounts[$id] = new BalancePostingAccount($id, $id, $id, '', $asset);
        }

        return $accounts;
    }
}
