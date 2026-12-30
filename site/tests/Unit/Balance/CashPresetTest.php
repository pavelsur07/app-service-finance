<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance;

use App\Balance\Application\CashPreset;
use App\Company\Enum\BusinessProfile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class CashPresetTest extends TestCase
{
    public function testBothProfilesCoverOnlyLeavesAndExistingAccounts(): void
    {
        $config = dirname(__DIR__, 3).'/config';
        $core = Yaml::parseFile($config.'/cash/cashflow_templates/core.yaml');
        $leaves = [];
        array_walk_recursive($core, static function ($value, $key) use (&$leaves): void {
            if ('code' === $key && !in_array($value, ['OP_IN', 'OP_OUT', 'OP_OUT_TAXES', 'FIN_IN', 'FIN_OUT', 'INV_IN', 'INV_OUT'], true)) {
                $leaves[] = $value;
            }
        });
        self::assertCount(30, $leaves);
        foreach (BusinessProfile::cases() as $profile) {
            $template = (new CashPreset($config))->read($profile);
            self::assertEqualsCanonicalizing($leaves, array_keys($template));
            $chart = file_get_contents($config.'/balance/templates/'.strtolower($profile->value).'.yaml');
            self::assertIsString($chart);
            foreach ($template as $accounts) {
                foreach ($accounts as $account) {
                    self::assertStringContainsString('code: '.$account."\n", $chart);
                }
            }
            self::assertSame(BusinessProfile::MARKETPLACE === $profile, in_array('ACC_AR_WB', $template['OP_IN_CUSTOMERS'], true));
            self::assertSame([], $template['OP_OUT_BANK_FEES']);
        }
    }
}
