<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance;

use App\Balance\Application\CashPreset;
use App\Company\Enum\BusinessProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class CashPresetTest extends TestCase
{
    /** Статья ДДС => статьи ОПиУ, чей долг она закрывает. */
    private const PAIRS = [
        'OP_OUT_SALARY' => ['OVERHEAD_PROD_PAYROLL', 'OVERHEAD_ADMIN_PAYROLL', 'OVERHEAD_SALES_PAYROLL'],
        'OP_OUT_PAYROLL_TAXES' => ['OVERHEAD_ADMIN_PAYROLL_TAX'],
        'OP_OUT_TAX_USN' => ['BELOW_EBITDA_USN'],
        'OP_OUT_TAX_VAT' => ['BELOW_EBITDA_VAT'],
        'OP_OUT_TAX_PROFIT' => ['BELOW_EBITDA_PROFIT_TAX'],
        'OP_OUT_RENT' => ['OVERHEAD_PROD_RENT'],
        'OP_OUT_UTILITIES' => ['OVERHEAD_PROD_MAINT'],
        'OP_OUT_TELECOM' => ['OVERHEAD_ADMIN_COMMUNICATIONS'],
        'OP_OUT_SOFTWARE' => ['OVERHEAD_ADMIN_SUBS', 'OVERHEAD_SALES_SUBS'],
        'OP_OUT_PROFESSIONAL' => ['OVERHEAD_ADMIN_CONTRACTORS'],
        'OP_OUT_MARKETING' => ['OVERHEAD_SALES_MARKETING', 'PROMO_EXTERNAL'],
        'OP_OUT_DELIVERY' => ['COGS_DELIVERY', 'PRODUCT_INFRA_LOGISTICS_TO_FF', 'PRODUCT_INFRA_LOGISTICS_FF_TO_MP'],
        'OP_OUT_BANK_FEES' => ['OVERHEAD_ADMIN_BANK', 'COGS_ACQUIRING'],
        'FIN_OUT_INTEREST' => ['BELOW_EBITDA_INTEREST'],
        'INV_IN_INTEREST' => ['BELOW_EBITDA_DEPOSIT_INTEREST_INCOME'],
        'FIN_OUT_DIVIDENDS' => ['PROFIT_DISTR_DIVIDENDS'],
        'INV_OUT_ASSET_PURCHASE' => ['BELOW_EBITDA_DEPRECIATION'],
        'OP_IN_CUSTOMERS' => ['REV_SALES'],
        'OP_OUT_CUSTOMER_REFUNDS' => ['REV_SALES_RETURNS'],
    ];

    #[DataProvider('profiles')]
    public function testCashRulesCoverOnlyLeavesAndExistingAccounts(BusinessProfile $profile): void
    {
        $leaves = [];
        $core = Yaml::parseFile(self::config().'/cash/cashflow_templates/core.yaml');
        array_walk_recursive($core, static function ($value, $key) use (&$leaves): void {
            if ('code' === $key && !in_array($value, ['OP_IN', 'OP_OUT', 'OP_OUT_TAXES', 'FIN_IN', 'FIN_OUT', 'INV_IN', 'INV_OUT'], true)) {
                $leaves[] = $value;
            }
        });
        self::assertCount(30, $leaves);
        $preset = (new CashPreset(self::config()))->read($profile);
        self::assertEqualsCanonicalizing($leaves, array_keys($preset['rules']));
        $chart = $this->chart($profile);
        foreach ($preset['rules'] as $accounts) {
            self::assertSame([], array_diff($accounts, array_keys($chart)));
        }
        self::assertSame(BusinessProfile::MARKETPLACE === $profile, in_array('ACC_AR_WB', $preset['rules']['OP_IN_CUSTOMERS'], true));
    }

    #[DataProvider('profiles')]
    public function testAccrualRulesCoverEveryLeafAndMeetPaymentsOnOneAccount(BusinessProfile $profile): void
    {
        $preset = (new CashPreset(self::config()))->read($profile);
        $chart = $this->chart($profile);
        $json = file_get_contents(self::config().'/finance/pl_templates/'.strtolower($profile->value).'.json');
        self::assertIsString($json);
        $leaves = [];
        $walk = static function (array $nodes) use (&$walk, &$leaves): void {
            foreach ($nodes as $node) {
                if (is_array($node)) {
                    if ('LEAF_INPUT' === ($node['type'] ?? null)) {
                        $leaves[] = $node['code'];
                    }
                    $walk($node);
                }
            }
        };
        $walk(json_decode($json, true, flags: \JSON_THROW_ON_ERROR));
        // Себестоимость и справочная выручка с СПП не проводятся, правило им не нужно.
        $expected = array_diff($leaves, ['COGS_PRODUCT_REV', 'COGS_PRODUCT_RET', 'REV_SPP_SALES', 'REV_SPP_RETURNS']);
        self::assertEqualsCanonicalizing($expected, array_keys($preset['accruals']));
        foreach (array_filter([...$preset['accruals'], ...$preset['sources']]) as $account) {
            self::assertArrayHasKey($account, $chart);
        }
        $checked = 0;
        foreach (self::PAIRS as $payment => $accruals) {
            foreach (array_intersect($accruals, array_keys($preset['accruals'])) as $accrual) {
                self::assertSame($preset['accruals'][$accrual], $preset['rules'][$payment][0] ?? null, $payment.' — '.$accrual);
                ++$checked;
            }
        }
        self::assertGreaterThan(17, $checked);
        self::assertSame(BusinessProfile::MARKETPLACE === $profile ? ['marketplace_wb' => 'ACC_AR_WB', 'marketplace_ozon' => 'ACC_AR_OZON'] : [], $preset['sources']);
    }

    /** Расход может прийти раньше оплаты и наоборот: счёт расчётов обязан пережить минус. */
    #[DataProvider('profiles')]
    public function testSettlementAccountsOfNewCompanyAllowNegative(BusinessProfile $profile): void
    {
        $preset = (new CashPreset(self::config()))->read($profile);
        $chart = $this->chart($profile);
        $denied = [];
        foreach (array_unique(array_filter([...$preset['accruals'], ...$preset['sources']])) as $account) {
            if (!$chart[$account]) {
                $denied[] = $account;
            }
        }
        self::assertSame(['ACC_FIXED_ASSETS'], $denied);
    }

    /** @return iterable<string, array{BusinessProfile}> */
    public static function profiles(): iterable
    {
        foreach (BusinessProfile::cases() as $profile) {
            yield $profile->value => [$profile];
        }
    }

    /** @return array<string, bool> код счёта => разрешён ли минус */
    private function chart(BusinessProfile $profile): array
    {
        $accounts = [];
        $walk = static function (array $nodes) use (&$walk, &$accounts): void {
            foreach ($nodes as $node) {
                foreach ($node['accounts'] ?? [] as $account) {
                    $accounts[$account['code']] = $account['allow_negative'] ?? false;
                }
                $walk($node['children'] ?? []);
            }
        };
        $walk(Yaml::parseFile(self::config().'/balance/templates/'.strtolower($profile->value).'.yaml')['articles']);

        return $accounts;
    }

    private static function config(): string
    {
        return dirname(__DIR__, 3).'/config';
    }
}
