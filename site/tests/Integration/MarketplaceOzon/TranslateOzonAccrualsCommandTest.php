<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceOzon;

use App\Company\Entity\Company;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceOperations\Facade\MarketplaceOperationsFacadeInterface;
use App\MarketplaceOzon\Application\Action\ConfirmOzonSourceTypeAction;
use App\MarketplaceOzon\Command\OzonTranslationHealthCheckCommand;
use App\MarketplaceOzon\Command\TranslateOzonAccrualsCommand;
use App\MarketplaceOzon\Infrastructure\Query\OzonTranslationStore;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TranslateOzonAccrualsCommandTest extends IntegrationTestCase
{
    private const RESOURCE = 'ozon.finance.accrual-by-day';
    private const ADS = 'ozon.ads.statistics';
    private const ORDERS = 'ozon.ads.statistics.orders';
    private const EXPENSE = 'ozon.ads.expense';
    private const CAMPAIGNS = 'ozon.ads.campaigns';
    private const DAY = '2026-11-10';
    private const CABINET = 'cabinet-1';

    private string $companyId;
    private string $listingId;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyId = Uuid::uuid7()->toString();
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('moz-'.$this->companyId.'@example.test')->build();
        $company = $this->company = CompanyBuilder::aCompany()->withId($this->companyId)->withOwner($owner)->build();
        $this->listingId = Uuid::uuid7()->toString();
        $listing = MarketplaceListingBuilder::aListing()->withId($this->listingId)->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('700')->build();
        $this->em->persist($owner);
        $this->em->persist($company);
        $this->em->persist($listing);
        $this->em->flush();
    }

    public function testTranslatesDayAndRepeatChangesNothing(): void
    {
        $this->facts(1, [$this->sale(1, '700'), $this->sale(2, '999'), $this->fee(3, 46, '-50.00')]);

        self::assertStringContainsString('1 due, 1 translated (13 operations)', $this->translate());

        $ops = $this->connection->fetchAllAssociative('SELECT kind, source_type, amount_minor, listing_id FROM mo_operation WHERE company_id = ? ORDER BY source_refs::text, source_type', [$this->companyId]);
        self::assertSame(['sale', 'ozon:field:sale_amount', 100000, $this->listingId], array_values($this->find($ops, 'ozon:field:sale_amount', $this->listingId)));
        self::assertSame(['storage', 'ozon:service:46', -5000, null], array_values($this->find($ops, 'ozon:service:46', null)));

        $day = $this->day();
        // итог дня = Σ total_amount: 2 × (1000 − 150 − 80) − 50; без листинга — 6 операций SKU 999
        self::assertSame([1, 3, 149000, 149000, 0, 6], [$day['facts_revision'], $day['fact_count'], $day['total_minor'], $day['canon_minor'], $day['quarantine_minor'], $day['unresolved_listing_count']]);

        self::assertStringContainsString('0 due', $this->translate());
        self::assertSame(13, $this->rows('mo_operation'));
    }

    public function testHealthCheckCatchesLostCanonRowsAndLaggingCabinet(): void
    {
        $this->facts(1, [$this->sale(1, '700'), $this->fee(3, 46, '-50.00')]);
        $this->translate();
        self::assertSame(Command::SUCCESS, $this->healthCheck(), 'канон = перевод, день вчерашний');

        self::assertSame(Command::FAILURE, $this->healthCheck('2026-11-13 09:20:00'), 'последний день кабинета — позавчера');

        $this->connection->executeStatement("DELETE FROM mo_operation WHERE company_id = ? AND source_type = 'ozon:service:46'", [$this->companyId]);
        self::assertSame(Command::FAILURE, $this->healthCheck(), 'строка канона потеряна');
    }

    public function testShipmentTimeFeeAndItsReversalAreTranslatedAsOtherDeductions(): void
    {
        $this->facts(1, [$this->fee(1, 139, '-25.50'), $this->fee(2, 139, '5.00')]);

        self::assertStringContainsString('1 due, 1 translated (2 operations)', $this->translate());
        $operations = $this->connection->fetchAllNumeric(
            'SELECT kind, source_type, amount_minor FROM mo_operation WHERE company_id = ? ORDER BY amount_minor',
            [$this->companyId],
        );
        self::assertSame([
            ['mp_other_deductions', 'ozon:service:139', -2550],
            ['mp_other_deductions', 'ozon:service:139', 500],
        ], $operations);
        self::assertSame(0, $this->rows('moz_quarantine'));
    }

    public function testExistingPendingShipmentTimeFeeWaitsForAdminDespiteKnownDefault(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO moz_source_type (source_type, name, status, first_seen_at)
             VALUES ('ozon:service:139', 'Тип Ozon 139', 'pending', now())",
        );
        $this->facts(1, [$this->fee(1, 139, '-25.50')]);

        $this->translate();
        self::assertSame(0, $this->rows('mo_operation'));
        self::assertSame(1, $this->rows('moz_quarantine'));

        /** @var ConfirmOzonSourceTypeAction $confirm */
        $confirm = self::getContainer()->get(ConfirmOzonSourceTypeAction::class);
        ($confirm)('ozon:service:139', 'mp_other_deductions', 'Сбор за увеличенное время на отгрузку', Uuid::uuid7()->toString());

        $this->translate();
        self::assertSame(1, $this->rows('mo_operation'));
        self::assertSame(0, $this->rows('moz_quarantine'));
    }

    public function testNewRevisionReplacesDay(): void
    {
        $this->facts(1, [$this->sale(1, '700'), $this->fee(3, 46, '-50.00')]);
        $this->translate();

        // ревизия 2: продажа исчезла, хранение изменилось, появился эквайринг
        $this->facts(2, [$this->fee(3, 46, '-70.00'), $this->fee(4, 1, '-10.00')]);
        self::assertStringContainsString('1 due, 1 translated (2 operations)', $this->translate());

        self::assertSame(-8000, $this->day()['total_minor']);
        self::assertSame(['ozon:service:1' => -1000, 'ozon:service:46' => -7000], $this->connection->fetchAllKeyValue(
            'SELECT source_type, amount_minor FROM mo_operation WHERE company_id = ? ORDER BY source_type',
            [$this->companyId],
        ));
    }

    public function testUnknownTypeWaitsInQuarantineUntilDecided(): void
    {
        $this->facts(1, [$this->fee(1, 12, '-30.00'), $this->fee(2, 46, '-50.00')]);
        $this->translate();

        self::assertSame(['ozon:service:46'], $this->connection->fetchFirstColumn('SELECT source_type FROM mo_operation WHERE company_id = ?', [$this->companyId]));
        self::assertSame([-8000, -5000, -3000], [$this->day()['total_minor'], $this->day()['canon_minor'], $this->day()['quarantine_minor']]);
        self::assertSame(['pending', 'Кросс-докинг'], array_values((array) $this->connection->fetchAssociative("SELECT status, name FROM moz_source_type WHERE source_type = 'ozon:service:12'")));

        $this->connection->executeStatement("UPDATE moz_source_type SET first_seen_at = '2026-11-09 09:00:00' WHERE source_type = 'ozon:service:12'");
        // день перевели заново перед проверкой: возраст кода от этого не обнуляется
        $this->connection->executeStatement("UPDATE moz_quarantine SET quarantined_at = '2026-11-11 09:00:00' WHERE company_id = ?", [$this->companyId]);
        self::assertSame(Command::FAILURE, $this->healthCheck());

        $this->connection->executeStatement("UPDATE moz_source_type SET kind = 'logistics_to', status = 'confirmed' WHERE source_type = 'ozon:service:12'");
        self::assertStringContainsString('1 due, 1 translated (2 operations)', $this->translate());
        self::assertSame(0, $this->rows('moz_quarantine'));
        self::assertSame(0, $this->day()['quarantine_minor']);
        self::assertSame(Command::SUCCESS, $this->healthCheck());
    }

    public function testRelinkResolvesListingThatAppearedLater(): void
    {
        $this->facts(1, [$this->sale(1, '800')]);
        $this->translate();
        self::assertSame(6, $this->day()['unresolved_listing_count']);

        $this->em->persist(MarketplaceListingBuilder::aListing()->withIndex(2)->forCompany($this->company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('800')->build());
        $this->em->flush();

        self::assertStringContainsString('0 due', $this->translate());
        self::assertStringContainsString('1 due', $this->translate(['--relink' => true]));
        self::assertSame(0, $this->day()['unresolved_listing_count']);
    }

    public function testCpcIsSplitBySkuSpendOfAdsStatisticsAndRetranslatedOnNewRevision(): void
    {
        $this->facts(1, [$this->fee(5, 41, '-100.00')]);
        $this->facts(1, [['campaign_id' => '1', 'sku' => '700', 'Расход, ₽, с НДС' => '30,00'], ['campaign_id' => '2', 'sku' => '999', 'Расход, ₽, с НДС' => '10,00']], self::ADS);

        self::assertStringContainsString('1 due, 1 translated (2 operations)', $this->translate());
        $cpc = fn (): array => $this->connection->fetchAllAssociative(
            "SELECT listing_id, amount_minor, allocation_key FROM mo_operation WHERE company_id = ? AND kind = 'ads_cpc' ORDER BY listing_id NULLS LAST",
            [$this->companyId],
        );
        // SKU 999 без листинга — его доля остаётся без SKU; Σ дня не меняется
        self::assertEquals([
            ['listing_id' => $this->listingId, 'amount_minor' => -7500, 'allocation_key' => 'ads_statistics_share'],
            ['listing_id' => null, 'amount_minor' => -2500, 'allocation_key' => null],
        ], $cpc());
        self::assertSame([-10000, 1], [$this->day()['canon_minor'], $this->day()['unresolved_listing_count']], 'SKU только из отчёта ждёт --relink');
        self::assertStringContainsString('0 due', $this->translate());

        // новая ревизия статистики — день переводится заново
        $this->facts(2, [['campaign_id' => '1', 'sku' => '700', 'Расход, ₽, с НДС' => '1 000,00']], self::ADS);
        self::assertStringContainsString('1 due, 1 translated (1 operations)', $this->translate());
        self::assertEquals([['listing_id' => $this->listingId, 'amount_minor' => -10000, 'allocation_key' => 'ads_statistics_share']], $cpc());
    }

    public function testPayPerOrderIsEstimatedByRevenueUntilOrdersReportArrives(): void
    {
        // выручка 3000 у SKU 700 (листинг) и 1000 у SKU 999 (без листинга)
        $this->facts(1, [$this->sale(1, '700', '3000.00'), $this->sale(2, '999'), $this->fee(5, 54, '-100.00')]);
        $this->facts(1, [['sku' => '700', 'Расход, ₽, с НДС' => '30,00']], self::ADS);
        $this->translate();

        $payPerOrder = fn (): array => $this->connection->fetchAllAssociative(
            "SELECT listing_id, amount_minor, allocation_key FROM mo_operation WHERE company_id = ? AND kind = 'ads_pay_per_order' ORDER BY listing_id NULLS LAST",
            [$this->companyId],
        );
        $estimated = fn (): array => self::getContainer()->get(MarketplaceOperationsFacadeInterface::class)
            ->estimatedSums($this->companyId, new \DateTimeImmutable(self::DAY), new \DateTimeImmutable(self::DAY));
        self::assertEquals([
            ['listing_id' => $this->listingId, 'amount_minor' => -7500, 'allocation_key' => 'revenue_share'],
            ['listing_id' => null, 'amount_minor' => -2500, 'allocation_key' => null],
        ], $payPerOrder());
        self::assertSame([self::CABINET => -7500], $estimated());
        $canon = $this->day()['canon_minor'];

        // отчёты по заказам: расход на заказанный SKU, сумма дня — из начисления
        $this->facts(1, [['sku' => '700', 'Расход, ₽' => '15,00'], ['sku' => '700', 'Расход, ₽' => '5,00'], ['sku' => '999', 'Расход, ₽' => '80,00']], self::ORDERS);
        self::assertStringContainsString('1 due, 1 translated', $this->translate());
        self::assertEquals([
            ['listing_id' => $this->listingId, 'amount_minor' => -2000, 'allocation_key' => 'ads_orders_report'],
            ['listing_id' => null, 'amount_minor' => -8000, 'allocation_key' => null],
        ], $payPerOrder());
        self::assertSame([], $estimated());
        self::assertSame($canon, $this->day()['canon_minor']);
        self::assertStringContainsString('0 due', $this->translate());

        // отчёт загружен пустым, а начисление есть — не оценка: разница без SKU и гейт сверки
        $this->facts(2, [], self::ORDERS);
        self::assertStringContainsString('1 due', $this->translate());
        self::assertSame([], $estimated());
        self::assertEquals([['listing_id' => null, 'amount_minor' => -10000, 'allocation_key' => null]], $payPerOrder());
        self::assertStringContainsString('1 orders report mismatches', $this->healthOutput('2026-11-12 09:20:00'));
    }

    public function testPayPerOrderReportBelowAccrualAllocatesOnlyReportedPart(): void
    {
        $this->facts(1, [$this->fee(5, 54, '-100.00')]);
        $this->facts(1, [['sku' => '700', 'Расход, ₽' => '30,00']], self::ORDERS);
        $this->translate();

        self::assertEquals([
            ['listing_id' => $this->listingId, 'amount_minor' => -3000, 'allocation_key' => 'ads_orders_report'],
            ['listing_id' => null, 'amount_minor' => -7000, 'allocation_key' => null],
        ], $this->ops('ads_pay_per_order'));
        // начисление оплаты за заказ приходит на D+2: вчерашний день не сверяется
        self::assertStringContainsString('0 orders report mismatches', $this->healthOutput());
        self::assertStringContainsString('1 orders report mismatches', $this->healthOutput('2026-11-12 09:20:00'));

        // разница в пределах 1 ₽ — округление: весь расход по отчёту, гейт молчит
        $this->facts(2, [['sku' => '700', 'Расход, ₽' => '99,50']], self::ORDERS);
        $this->translate();
        self::assertEquals([['listing_id' => $this->listingId, 'amount_minor' => -10000, 'allocation_key' => 'ads_orders_report']], $this->ops('ads_pay_per_order'));
        self::assertStringContainsString('0 orders report mismatches', $this->healthOutput('2026-11-12 09:20:00'));
    }

    public function testPayPerOrderEstimateUsesOrderedSkusOfDayAndAlertsWhenStale(): void
    {
        // продажа дня — у SKU без листинга, а заказали SKU 700: оценка по заказанному
        $this->facts(1, [$this->sale(1, '999'), $this->fee(5, 54, '-100.00')]);
        $this->connection->executeStatement(
            "INSERT INTO mord_line (company_id, channel, order_ref, line_key, connection_ref, source, period_date, order_date, marketplace_sku, size, quantity, amount_minor, status, raw_status)
             VALUES (?, 'ozon', 'P-1', '700', ?, 'fbo', ?, ?, '700', '', 1, 50000, 'ordered', 'awaiting_packaging')",
            [$this->companyId, self::CABINET, self::DAY, self::DAY],
        );
        $this->translate();

        self::assertEquals([['listing_id' => $this->listingId, 'amount_minor' => -10000, 'allocation_key' => 'revenue_share']], $this->ops('ads_pay_per_order'));
        self::assertStringContainsString('0 stale estimates', $this->healthOutput('2026-11-12 09:20:00'));
        self::assertStringContainsString('1 stale estimates', $this->healthOutput('2026-11-13 09:20:00'));
    }

    public function testPrepaymentSpendIsExpenseOfItsDayAndTopUpIsAdvance(): void
    {
        $this->facts(1, [$this->fee(5, 33, '-500.00'), $this->fee(6, 54, '-100.00')]);
        $this->facts(1, [
            ['id' => '1', 'date' => self::DAY, 'moneySpent' => '0', 'bonusSpent' => '0', 'prepaymentSpent' => '200,00'],
            ['id' => '2', 'date' => self::DAY, 'moneySpent' => '100,00', 'bonusSpent' => '50,00', 'prepaymentSpent' => '300,00'],
            ['id' => '3', 'date' => self::DAY, 'moneySpent' => '0', 'bonusSpent' => '0', 'prepaymentSpent' => '10,00'],
        ], self::EXPENSE);
        $this->facts(1, [
            ['id' => '1', 'advObjectType' => 'SKU', 'state' => 'CAMPAIGN_STATE_RUNNING'],
            ['id' => '2', 'advObjectType' => 'SEARCH_PROMO', 'state' => 'CAMPAIGN_STATE_RUNNING'],
            ['id' => '3', 'advObjectType' => 'BANNER', 'state' => 'CAMPAIGN_STATE_RUNNING'],
        ], self::CAMPAIGNS);
        $this->facts(1, [['sku' => '700', 'Расход, ₽, с НДС' => '1,00']], self::ADS);
        // отчёт по заказам = деньги + предоплата SEARCH_PROMO (бонусы — не расход)
        $this->facts(1, [['sku' => '700', 'Расход, ₽' => '400,00']], self::ORDERS);
        $this->translate();

        self::assertEquals([['listing_id' => $this->listingId, 'amount_minor' => -20000, 'allocation_key' => 'ads_statistics_share']], $this->ops('ads_cpc'));
        self::assertEquals([
            ['listing_id' => $this->listingId, 'amount_minor' => -10000, 'allocation_key' => 'ads_orders_report'],
            ['listing_id' => $this->listingId, 'amount_minor' => -30000, 'allocation_key' => 'ads_orders_report'],
        ], $this->ops('ads_pay_per_order'));
        self::assertEquals([['listing_id' => null, 'amount_minor' => -50000, 'allocation_key' => null]], $this->ops('ads_settlement'), 'пополнение — справочно');
        // BANNER без решения — в карантине
        self::assertSame([-60000, -1000], [$this->day()['canon_minor'], $this->day()['quarantine_minor']]);
        self::assertStringContainsString('0 orders report mismatches', $this->healthOutput('2026-11-12 09:20:00'));
    }

    public function testTopUpStaysExpenseOnDayWithoutExpenseReport(): void
    {
        $this->facts(1, [$this->fee(5, 33, '-500.00')]);
        $this->translate();

        // как раньше: по решению администратора (на проде — ads_cpc), в тесте решения нет — карантин
        self::assertSame([], $this->ops('ads_settlement'));
        self::assertSame(-50000, $this->day()['quarantine_minor']);
    }

    public function testPayPerOrderWithoutSalesStaysOnCabinet(): void
    {
        $this->facts(1, [$this->fee(5, 54, '-100.00')]);
        $this->translate();

        self::assertSame([[null, -10000]], array_map(
            static fn (array $r): array => [$r['listing_id'], (int) $r['amount_minor']],
            $this->connection->fetchAllAssociative("SELECT listing_id, amount_minor FROM mo_operation WHERE company_id = ? AND kind = 'ads_pay_per_order'", [$this->companyId]),
        ));
    }

    public function testCpcWithoutAdsStatisticsStaysOnCabinet(): void
    {
        $this->facts(1, [$this->fee(5, 41, '-100.00')]);
        $this->translate();

        self::assertSame([[null, -10000]], array_map(
            static fn (array $r): array => [$r['listing_id'], (int) $r['amount_minor']],
            $this->connection->fetchAllAssociative("SELECT listing_id, amount_minor FROM mo_operation WHERE company_id = ? AND kind = 'ads_cpc'", [$this->companyId]),
        ));
    }

    /**
     * @param list<array<string, mixed>> $accruals
     */
    private function facts(int $revision, array $accruals, string $resource = self::RESOURCE): void
    {
        $period = ['company' => $this->companyId, 'connection' => self::CABINET, 'resource' => $resource, 'period' => self::DAY];
        foreach ($accruals as $i => $accrual) {
            $this->connection->executeStatement(
                'INSERT INTO sf_fact (id, company_id, connection_ref, resource_type, period_key, source_key, payload_hash, payload, first_revision, last_seen_revision, created_at)
                 VALUES (gen_random_uuid(), :company, :connection, :resource, :period, :key, md5(:payload), CAST(:payload AS jsonb), :revision, :revision, now())',
                $period + ['key' => isset($accrual['accrual_id']) ? 'ozon:accrual-by-day:'.$accrual['accrual_id'] : $resource.':'.$i.':r'.$revision, 'payload' => json_encode($accrual, \JSON_THROW_ON_ERROR), 'revision' => $revision],
            );
        }
        $this->connection->executeStatement(
            'INSERT INTO sf_period (id, company_id, connection_ref, resource_type, period_key, current_revision, fact_count, updated_at)
             VALUES (gen_random_uuid(), :company, :connection, :resource, :period, :revision, :count, now())
             ON CONFLICT (company_id, connection_ref, resource_type, period_key) DO UPDATE SET current_revision = EXCLUDED.current_revision, fact_count = EXCLUDED.fact_count',
            $period + ['revision' => $revision, 'count' => \count($accruals)],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function sale(int $id, string $sku, string $amount = '1000.00'): array
    {
        $m = static fn (string $a): array => ['amount' => $a, 'currency' => 'RUB'];

        return [
            'accrual_id' => $id,
            'accrued_category' => 'POSTING',
            'total_amount' => $m(bcsub($amount, '230', 2)),
            'posting' => ['products' => [[
                'sku' => (int) $sku,
                'quantity' => 1,
                'commission' => ['sale_amount' => $m($amount), 'sale_price' => $m('600.00'), 'bonus' => $m('390.00'), 'coinvestment' => $m('10.00'), 'sale_commission' => $m('-150.00')],
                'delivery' => ['services' => [['type_id' => 32, 'accrued' => $m('-60.00')], ['type_id' => 29, 'accrued' => $m('-20.00')]]],
            ]]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fee(int $id, int $typeId, string $amount): array
    {
        return ['accrual_id' => $id, 'accrued_category' => 'NON_ITEM', 'total_amount' => ['amount' => $amount, 'currency' => 'RUB'], 'non_item_fee' => ['type_id' => $typeId, 'accrued' => ['amount' => $amount, 'currency' => 'RUB']]];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function translate(array $options = []): string
    {
        $tester = new CommandTester(self::getContainer()->get(TranslateOzonAccrualsCommand::class));
        $tester->execute($options);

        return $tester->getDisplay();
    }

    private function healthCheck(string $now = '2026-11-11 09:20:00'): int
    {
        $c = self::getContainer();

        return (new CommandTester(new OzonTranslationHealthCheckCommand(
            $c->get(MarketplaceRawFactsFacadeInterface::class),
            $c->get(OzonTranslationStore::class),
            $c->get(MarketplaceOperationsFacadeInterface::class),
            new MockClock($now),
            new NullLogger(),
        )))->execute([]);
    }

    private function healthOutput(string $now = '2026-11-11 09:20:00'): string
    {
        $c = self::getContainer();
        $tester = new CommandTester(new OzonTranslationHealthCheckCommand(
            $c->get(MarketplaceRawFactsFacadeInterface::class),
            $c->get(OzonTranslationStore::class),
            $c->get(MarketplaceOperationsFacadeInterface::class),
            new MockClock($now),
            new NullLogger(),
        ));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ops(string $kind): array
    {
        return array_map(static fn (array $r): array => ['listing_id' => $r['listing_id'], 'amount_minor' => (int) $r['amount_minor'], 'allocation_key' => $r['allocation_key']], $this->connection->fetchAllAssociative(
            'SELECT listing_id, amount_minor, allocation_key FROM mo_operation WHERE company_id = ? AND kind = ? ORDER BY listing_id NULLS LAST, amount_minor DESC',
            [$this->companyId, $kind],
        ));
    }

    /**
     * @return array<string, int>
     */
    private function day(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT facts_revision, fact_count, total_minor, canon_minor, quarantine_minor, unresolved_listing_count FROM moz_day WHERE company_id = ? AND operation_date = ?',
            [$this->companyId, self::DAY],
        );
        self::assertIsArray($row);

        return array_map('intval', $row);
    }

    private function rows(string $table): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE company_id = ?', $table), [$this->companyId]);
    }

    /**
     * @param list<array<string, mixed>> $ops
     *
     * @return array<string, mixed>
     */
    private function find(array $ops, string $sourceType, ?string $listingId): array
    {
        foreach ($ops as $op) {
            if ($op['source_type'] === $sourceType && $op['listing_id'] === $listingId) {
                $op['amount_minor'] = (int) $op['amount_minor'];

                return $op;
            }
        }
        self::fail('no operation '.$sourceType);
    }
}
