<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Domain\Policy;

use App\Balance\Application\DTO\BalancePostingAccount;
use App\Balance\Domain\Policy\CashPostingLines;
use App\Balance\Enum\BalanceDirection;
use App\Balance\Exception\BalanceLedgerException;
use PHPUnit\Framework\TestCase;

final class CashPostingLinesTest extends TestCase
{
    public function testLoanIncreasesBothMoneyAndLiability(): void
    {
        self::assertSame([
            ['accountId' => 'bank', 'direction' => 'increase', 'amount' => '9007199254740992.01'],
            ['accountId' => 'loan', 'direction' => 'increase', 'amount' => '9007199254740992.01'],
        ], CashPostingLines::calculate($this->account('bank'), BalanceDirection::INCREASE, '9007199254740992.01', 'RUB', [
            ['account' => $this->account('loan', false), 'amount' => '9007199254740992.01'],
        ]));
    }

    public function testSplitCombinesRepeatedAccountsAndKeepsBothSidesBalanced(): void
    {
        self::assertSame([
            ['accountId' => 'bank', 'direction' => 'decrease', 'amount' => '12.30'],
            ['accountId' => 'advance', 'direction' => 'increase', 'amount' => '10.10'],
            ['accountId' => 'loan', 'direction' => 'decrease', 'amount' => '2.20'],
        ], CashPostingLines::calculate($this->account('bank'), BalanceDirection::DECREASE, '12.30', 'RUB', [
            ['account' => $this->account('advance'), 'amount' => '10.09'],
            ['account' => $this->account('loan', false), 'amount' => '2.20'],
            ['account' => $this->account('advance'), 'amount' => '0.01'],
        ]));
    }

    public function testTransferMovesMoneyBetweenTwoAssets(): void
    {
        self::assertSame([
            ['accountId' => 'bank', 'direction' => 'decrease', 'amount' => '10.00'],
            ['accountId' => 'cash', 'direction' => 'increase', 'amount' => '10.00'],
        ], CashPostingLines::calculate($this->account('bank'), BalanceDirection::DECREASE, '10', 'RUB', [
            ['account' => $this->account('cash'), 'amount' => '10'],
        ]));
    }

    public function testPartialSplitCannotProduceAPosting(): void
    {
        $this->expectException(BalanceLedgerException::class);
        CashPostingLines::calculate($this->account('bank'), BalanceDirection::INCREASE, '10', 'RUB', [
            ['account' => $this->account('receivable'), 'amount' => '9.99'],
        ]);
    }

    public function testCannotPostToSameAccount(): void
    {
        $this->expectException(BalanceLedgerException::class);
        CashPostingLines::calculate($this->account('bank'), BalanceDirection::DECREASE, '10', 'RUB', [
            ['account' => $this->account('bank'), 'amount' => '10'],
        ]);
    }

    public function testMoneyMustBeAnAsset(): void
    {
        $this->expectException(BalanceLedgerException::class);
        CashPostingLines::calculate($this->account('loan', false), BalanceDirection::INCREASE, '10', 'RUB', [
            ['account' => $this->account('bank'), 'amount' => '10'],
        ]);
    }

    private function account(string $id, bool $asset = true): BalancePostingAccount
    {
        return new BalancePostingAccount($id, $id, $id, '', $asset);
    }
}
