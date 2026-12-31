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

    public function testNamesTheRuleAndItsLevel(): void
    {
        $keys = CashPostingRules::keys('tx', false, 'cat', 'party');
        self::assertNull(CashPostingRules::match($keys, ['category:in:cat' => 'a']));
        self::assertSame($keys[1], CashPostingRules::match($keys, [$keys[2] => 'c', $keys[1] => 'b']));
        self::assertSame(['operation', 'party', 'category'], array_map(CashPostingRules::level(...), $keys));
    }

    public function testMoreSpecificRuleOverridesOnlyItsOwnArticleDirectionAndParty(): void
    {
        [$operation, $party, $category] = CashPostingRules::keys('tx', false, 'cat', 'party');
        foreach ([[$operation, $party], [$operation, $category], [$party, $category]] as [$specific, $general]) {
            self::assertTrue(CashPostingRules::overrides($specific, $general));
            self::assertFalse(CashPostingRules::overrides($general, $specific));
        }
        self::assertFalse(CashPostingRules::overrides($party, $party));
        self::assertFalse(CashPostingRules::overrides('tx:tx:other:out:cat', $party));
        self::assertFalse(CashPostingRules::overrides('party:party:in:cat', $category));
        self::assertFalse(CashPostingRules::overrides('party:party:out:other', $category));
        self::assertFalse(CashPostingRules::overrides('money:a', 'money:a'));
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
