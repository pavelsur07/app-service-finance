<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Domain\Policy;

use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Exception\BalanceLedgerException;
use PHPUnit\Framework\TestCase;

final class CashPostingRulesTest extends TestCase
{
    public function testSpecificDecisionOverridesPartyThenCategoryAndNeverCrossesDirection(): void
    {
        $keys = CashPostingRules::keys('tx', true, 'cat', 'party');
        self::assertSame(['tx:tx:party:in:cat', 'party:party:in:cat', 'category:in:cat'], $keys);
        self::assertSame([], array_intersect($keys, CashPostingRules::keys('tx', false, 'cat', 'party')));
        self::assertSame(['tx:tx:party:in:'], CashPostingRules::keys('tx', true, null, 'party'));
        $rules = array_combine($keys, ['a', 'b', 'c']);
        foreach ($rules as $key => $expected) {
            self::assertSame($expected, CashPostingRules::resolve($keys, $rules));
            unset($rules[$key]);
        }
        $this->expectException(BalanceLedgerException::class);
        CashPostingRules::resolve($keys, []);
    }

    public function testOnlyExplicitSettlementAccountsCanBeSelected(): void
    {
        self::assertTrue(CashPostingRules::eligible('AP_SUPPLIERS', false));
        self::assertTrue(CashPostingRules::eligible('AR_MARKETPLACES', true));
        self::assertFalse(CashPostingRules::eligible('RETAINED_RESULT', false));
        self::assertFalse(CashPostingRules::eligible('INV_WAREHOUSE', true));
        self::assertFalse(CashPostingRules::eligible('AP_SUPPLIERS', true));
    }
}
