<?php

declare(strict_types=1);

namespace App\Tests\Unit\Marketplace\Infrastructure\Provider;

use App\Marketplace\Application\Exception\DefaultCostMappingConfigException;
use App\Marketplace\Enum\DefaultCostMappingConfidence;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Infrastructure\Provider\DefaultCostMappingYamlProvider;
use PHPUnit\Framework\TestCase;

final class DefaultCostMappingYamlProviderTest extends TestCase
{
    private const DEFAULT_CONFIG_PATH = __DIR__.'/../../../../../config/marketplace/default_cost_mapping.yaml';
    private const FIXTURES_DIR = __DIR__.'/../../../../Fixtures/Marketplace/Provider';
    private const NEW_OZON_COST_MAPPINGS = [
        'ozon_temporary_storage' => 'OPEX_WH_STORAGE',
        'ozon_rfbs_client_delivery_charge' => 'COGS_DELIVERY',
        'ozon_customer_chat_points' => 'PROMO_INTERNAL',
        'ozon_cargo_delivery_acceptance_point' => 'COGS_DELIVERY',
        'ozon_cargo_handling_partner' => 'COGS_DELIVERY',
        'ozon_courier_delivery_partner' => 'COGS_DELIVERY',
        'ozon_courier_return_partner' => 'COGS_RETURNS_DELIVERY',
        'ozon_cargo_courier_delivery_partner' => 'COGS_DELIVERY',
        'ozon_additional_packaging_warehouse' => 'OPEX_WH_STORAGE',
        'ozon_site_advertising' => 'PROMO_INTERNAL',
        'ozon_sending_push_notifications' => 'PROMO_INTERNAL',
        'ozon_pin_review' => 'PROMO_INTERNAL',
        'ozon_marketing_action_operation' => 'PROMO_INTERNAL',
        'ozon_marketing_services_subscription' => 'PROMO_INTERNAL',
        'ozon_fines_shipment_delay_rated' => 'OPEX_WH_PENALTIES',
        'ozon_fines_shipment_delay_rated_cancelled' => 'OPEX_WH_PENALTIES',
        'ozon_fines_cancellation' => 'OPEX_WH_PENALTIES',
        'ozon_fines_incomplete' => 'OPEX_WH_PENALTIES',
        'ozon_fines_wrong_item' => 'OPEX_WH_PENALTIES',
        'ozon_defect_rate_shipment_delay' => 'OPEX_WH_PENALTIES',
        'ozon_defect_rate_incomplete' => 'OPEX_WH_PENALTIES',
        'ozon_defect_rate_wrong_item' => 'OPEX_WH_PENALTIES',
        'ozon_defect_rate_cancellation' => 'OPEX_WH_PENALTIES',
        'ozon_service_fee_rfbs' => 'OPEX_WH_MP_DEDUCTIONS',
        'ozon_fines_shipment_delay' => 'OPEX_WH_PENALTIES',
        'ozon_fines_customer_complaint' => 'OPEX_WH_PENALTIES',
        'ozon_defect_rate_fine' => 'OPEX_WH_PENALTIES',
        'ozon_penalty_undeliverable' => 'OPEX_WH_PENALTIES',
        'ozon_fines_prohibited_products' => 'OPEX_WH_PENALTIES',
        'ozon_original_label' => 'OPEX_WH_MP_DEDUCTIONS',
        'ozon_charity' => 'OPEX_WH_MP_DEDUCTIONS',
        'ozon_partial_compensation_to_client' => 'OPEX_WH_MP_DEDUCTIONS',
    ];

    public function testItReadsDefaultConfigSuccessfully(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::DEFAULT_CONFIG_PATH);

        $all = $provider->getAll();

        self::assertArrayHasKey(MarketplaceType::OZON->value, $all);
    }

    public function testItReturnsOzonRules(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::DEFAULT_CONFIG_PATH);

        $ruleSet = $provider->getForMarketplace(MarketplaceType::OZON);

        self::assertGreaterThan(0, $ruleSet->count());
        self::assertSame(MarketplaceType::OZON, $ruleSet->getMarketplace());

        $commission = $ruleSet->getByCostCode('ozon_sale_commission');
        self::assertNotNull($commission);
        self::assertSame('COGS_MP_COMMISSION', $commission->getPlCode());

        $acquiring = $ruleSet->getByCostCode('ozon_acquiring');
        self::assertNotNull($acquiring);
        self::assertSame('COGS_ACQUIRING', $acquiring->getPlCode());
    }

    public function testMarketplaceWithoutRulesReturnsEmptyRuleSet(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::DEFAULT_CONFIG_PATH);

        $ruleSet = $provider->getForMarketplace(MarketplaceType::YANDEX_MARKET);

        self::assertSame(0, $ruleSet->count());
        self::assertSame(MarketplaceType::YANDEX_MARKET, $ruleSet->getMarketplace());
    }

    public function testNewOzonCostCodesHaveDefaultPlMappings(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::DEFAULT_CONFIG_PATH);

        $ruleSet = $provider->getForMarketplace(MarketplaceType::OZON);

        foreach (self::NEW_OZON_COST_MAPPINGS as $costCode => $expectedPlCode) {
            $rule = $ruleSet->getByCostCode($costCode);

            self::assertNotNull($rule, sprintf('Missing default PL mapping for "%s".', $costCode));
            self::assertSame($expectedPlCode, $rule->getPlCode(), sprintf('Unexpected PL mapping for "%s".', $costCode));
            self::assertTrue($rule->isIncludeInPl(), sprintf('"%s" must affect P&L.', $costCode));
        }
    }

    public function testWbLoyaltyDiscountCompensationGoesToMarketplaceCompensations(): void
    {
        // 23.11 Владелец: компенсация WB — «Компенсации МП» (СМ3), как ozon_compensation, а не продвижение.
        $rule = (new DefaultCostMappingYamlProvider(self::DEFAULT_CONFIG_PATH))
            ->getForMarketplace(MarketplaceType::WILDBERRIES)
            ->getByCostCode('wb_loyalty_discount_compensation');

        self::assertNotNull($rule);
        self::assertSame('OPEX_WH_COMPENSATION', $rule->getPlCode());
        self::assertTrue($rule->isIncludeInPl());
    }

    public function testDuplicateCostCodeThrowsException(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::FIXTURES_DIR.'/invalid_duplicate_cost_code.yaml');

        $this->expectException(DefaultCostMappingConfigException::class);
        $this->expectExceptionMessage('Duplicate cost_code');

        $provider->getAll();
    }

    public function testInvalidConfidenceThrowsException(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::FIXTURES_DIR.'/invalid_confidence.yaml');

        $this->expectException(DefaultCostMappingConfigException::class);
        $this->expectExceptionMessage('invalid confidence');

        $provider->getAll();
    }

    public function testMissingRequiredFieldThrowsException(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::FIXTURES_DIR.'/missing_required_field.yaml');

        $this->expectException(DefaultCostMappingConfigException::class);
        $this->expectExceptionMessage('pl_code');

        $provider->getAll();
    }

    public function testDefaultsAreAppliedForOptionalFields(): void
    {
        $provider = new DefaultCostMappingYamlProvider(self::FIXTURES_DIR.'/defaults_optional_fields.yaml');

        $ruleSet = $provider->getForMarketplace(MarketplaceType::OZON);
        $rule = $ruleSet->getByCostCode('ozon_sale_commission');

        self::assertNotNull($rule);
        self::assertTrue($rule->isNegative());
        self::assertSame(DefaultCostMappingConfidence::HIGH, $rule->getConfidence());
    }
}
