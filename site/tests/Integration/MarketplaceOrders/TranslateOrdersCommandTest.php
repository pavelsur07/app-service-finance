<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceOrders;

use App\MarketplaceOrders\Application\DTO\OrdersGap;
use App\MarketplaceOrders\Command\OrdersHealthCheckCommand;
use App\MarketplaceOrders\Command\TranslateOrdersCommand;
use App\MarketplaceOrders\Domain\OrderLine;
use App\MarketplaceOrders\Domain\OrderStatus;
use App\MarketplaceOrders\Domain\OzonOrderTranslator;
use App\MarketplaceOrders\Domain\WbSaleTranslator;
use App\MarketplaceOrders\Facade\MarketplaceOrdersFacade;
use App\MarketplaceOrders\Facade\MarketplaceOrdersFacadeInterface;
use App\MarketplaceOrders\Infrastructure\Query\OrdersStore;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TranslateOrdersCommandTest extends IntegrationTestCase
{
    private const DAY = '2026-11-11';

    private string $companyId;
    private string $otherCompanyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyId = Uuid::uuid7()->toString();
        $this->otherCompanyId = Uuid::uuid7()->toString();
    }

    public function testTranslatesBothChannelsIntoCohortsAndRepeatChangesNothing(): void
    {
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, [
            'ozon:orders:A' => self::posting('A', 'delivered', [[11, 2, '1000.0000']]),
            'ozon:orders:B' => self::posting('B', 'cancelled', [[11, 1, '1000.0000']]),
            'ozon:orders:C' => self::posting('C', 'delivering', [[11, 3, '900.0000'], [12, 1, '50.5000']]),
            'ozon:orders:D' => self::posting('D', 'delivered', [[11, 1, '1000.0000']], '2026-11-10T20:59:00Z'),
        ]);
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBS, self::DAY, 1, ['ozon:orders:E' => self::posting('E', 'delivered', [[11, 1, '1100.0000']])]);
        // Отчёт WB за 12.11: продажа и возврат заказов 11.11.
        $this->facts($this->companyId, 'wb-1', WbSaleTranslator::RESOURCE, '2026-11-12', 1, [
            'wb:sales-report.daily:1' => self::wbRow('s-1', 'Продажа', 2, 500),
            'wb:sales-report.daily:2' => self::wbRow('s-2', 'Возврат', 1, 500),
        ]);
        $this->facts($this->otherCompanyId, 'oz-9', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, ['ozon:orders:X' => self::posting('X', 'delivered', [[11, 9, '1.0000']])]);

        self::assertStringContainsString('4 due, 4 translated (7 lines), 0 failed', $this->translate());
        self::assertSame(Command::SUCCESS, $this->healthCheck());

        $cohorts = $this->facade()->cohortRows($this->companyId, new \DateTimeImmutable(self::DAY), new \DateTimeImmutable(self::DAY));
        $bySku = [];
        foreach ($cohorts as $row) {
            $bySku[$row->channel.':'.$row->marketplaceSku] = [$row->orderedQty, $row->soldQty, $row->soldAmountMinor, $row->cancelledQty, $row->inTransitQty, $row->size];
        }
        self::assertSame([
            'ozon:11' => [7, 3, 310_000, 1, 3, ''],
            'ozon:12' => [1, 0, 0, 0, 1, ''],
            'wildberries:245560011' => [null, 2, 100_000, null, null, 'M'],
        ], $bySku, 'FBO и FBS вместе; отправление 10.11 по МСК — не в этом дне; у WB только продажи; чужая компания не видна');
        self::assertSame([], $this->facade()->cohortRows($this->companyId, new \DateTimeImmutable(self::DAY), new \DateTimeImmutable(self::DAY), 'yandex'));
        self::assertCount(1, $this->facade()->cohortRows($this->companyId, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable(self::DAY), 'wildberries'));
        self::assertSame(['ozon', 'wildberries'], array_map(static fn ($c): string => $c->channel, $this->facade()->coverage($this->companyId)));

        self::assertStringContainsString('0 due', $this->translate());
        self::assertSame(6, $this->lines($this->companyId), 'повтор — те же строки');
    }

    public function testNewRevisionReplacesOnlyItsDayAndLimitPerResource(): void
    {
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, ['ozon:orders:A' => self::posting('A', 'delivering', [[11, 2, '10']])]);
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, '2026-11-12', 1, ['ozon:orders:B' => self::posting('B', 'delivering', [[11, 1, '10']], '2026-11-12T09:00:00Z')]);
        self::assertStringContainsString('2 due, 1 translated', $this->translate(['--limit' => '1']));
        self::assertStringContainsString('1 due, 1 translated', $this->translate());

        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 2, ['ozon:orders:A' => self::posting('A', 'delivered', [[11, 2, '10']])]);
        self::assertStringContainsString('1 due, 1 translated (1 lines)', $this->translate());
        self::assertSame(
            [['order_ref' => 'A', 'status' => 'delivered'], ['order_ref' => 'B', 'status' => 'ordered']],
            $this->connection->fetchAllAssociative('SELECT order_ref, status FROM mord_line WHERE company_id = ? ORDER BY order_ref', [$this->companyId]),
            'смена статуса заменила строку своего дня, соседний день не тронут',
        );
    }

    public function testBrokenDayFailsAloneAndGateSeesProblems(): void
    {
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, ['ozon:orders:A' => self::posting('A', 'delivered', [[11, 1, '10']])]);
        self::assertSame(Command::FAILURE, $this->healthCheck(), 'день с фактами не переведён');
        $this->translate();
        self::assertSame(Command::SUCCESS, $this->healthCheck());

        $this->connection->executeStatement('UPDATE mord_line SET quantity = 5 WHERE company_id = ?', [$this->companyId]);
        self::assertSame(Command::FAILURE, $this->healthCheck(), 'строки разошлись с контрольной суммой');
        $this->connection->executeStatement('UPDATE mord_line SET quantity = 1 WHERE company_id = ?', [$this->companyId]);

        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 2, ['ozon:orders:A' => self::posting('A', 'teleported', [[11, 1, '10']])]);
        self::assertStringContainsString('1 due, 1 translated', $this->translate());
        self::assertSame(Command::FAILURE, $this->healthCheck(), 'статус вне словаря при переведённых днях');
        self::assertSame('ordered', $this->connection->fetchOne('SELECT status FROM mord_line WHERE company_id = ?', [$this->companyId]), 'неизвестный статус — «заказан»');

        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 3, ['ozon:orders:A' => self::posting('A', 'delivered', [[11, 2, '10']])]);
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBS, self::DAY, 1, ['ozon:orders:Z' => self::posting('Z', 'delivered', [[11, 1, null]])]);
        $output = $this->translate();
        self::assertStringContainsString('1 failed', $output, 'товар без цены — день не переведён');
        self::assertStringContainsString('2 due, 1 translated', $output, 'сбой дня не мешает другому');
        self::assertSame(Command::FAILURE, $this->healthCheck(), 'непереведённый день');
        self::assertEquals([new OrdersGap('ozon', self::DAY, self::DAY)], $this->facade()->gaps($this->companyId), 'непереведённый день виден отчёту');
    }

    public function testGapOfWbReportDayCoversOrderDaysBeforeIt(): void
    {
        $this->facts($this->companyId, 'wb-1', WbSaleTranslator::RESOURCE, '2026-11-12', 1, ['wb:sales-report.daily:1' => self::wbRow('s-1', 'Продажа', 1, 500)]);
        $this->facts($this->otherCompanyId, 'oz-9', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, ['ozon:orders:X' => self::posting('X', 'delivered', [[11, 1, '1.0000']])]);

        self::assertEquals([new OrdersGap('wildberries', '2026-10-13', '2026-11-12')], $this->facade()->gaps($this->companyId), 'продажи дня отчёта — из заказов до 30 дней раньше; чужая компания не видна');
        $this->translate();
        self::assertSame([], $this->facade()->gaps($this->companyId));
    }

    public function testGateSeesLinesWithoutTranslatedDay(): void
    {
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, ['ozon:orders:A' => self::posting('A', 'delivered', [[11, 1, '10']])]);
        $this->translate();
        $this->connection->executeStatement(
            "INSERT INTO mord_line (company_id, channel, order_ref, line_key, connection_ref, source, period_date, order_date, marketplace_sku, size, quantity, amount_minor, status, raw_status)
             VALUES (?, 'ozon', 'B', '11', 'oz-1', 'fbo', '2026-11-12', '2026-11-12', '11', '', 1, 10, 'delivered', 'delivered')",
            [$this->companyId],
        );

        self::assertSame(Command::FAILURE, $this->healthCheck(), 'строка дня, которого нет в mord_day');
    }

    public function testOlderRevisionDoesNotOverwriteNewerDay(): void
    {
        /** @var OrdersStore $store */
        $store = self::getContainer()->get(OrdersStore::class);
        $line = static fn (string $ref): OrderLine => new OrderLine($ref, '11', self::DAY, '11', '', 1, 100, OrderStatus::DELIVERED, 'delivered');

        self::assertTrue($store->replaceDay($this->companyId, 'ozon', 'oz-1', 'fbo', self::DAY, 2, [$line('NEW')]));
        self::assertFalse($store->replaceDay($this->companyId, 'ozon', 'oz-1', 'fbo', self::DAY, 1, [$line('OLD')]), 'параллельный прогон со старой ревизией');
        self::assertSame(['NEW'], $this->connection->fetchFirstColumn('SELECT order_ref FROM mord_line WHERE company_id = ?', [$this->companyId]));
    }

    public function testSamePostingInTwoCabinetsIsKeptInBoth(): void
    {
        $this->facts($this->companyId, 'oz-1', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, ['ozon:orders:A' => self::posting('A', 'delivered', [[11, 1, '10']])]);
        $this->facts($this->companyId, 'oz-2', OzonOrderTranslator::RESOURCE_FBO, self::DAY, 1, ['ozon:orders:A' => self::posting('A', 'delivered', [[11, 1, '10']])]);

        self::assertStringContainsString('2 due, 2 translated (2 lines), 0 failed', $this->translate());
        self::assertSame(Command::SUCCESS, $this->healthCheck());
    }

    /**
     * @param list<array{int, int, ?string}> $products [sku, шт, цена]
     *
     * @return array<string, mixed>
     */
    private static function posting(string $number, string $status, array $products, string $createdAt = '2026-11-11T09:00:00Z'): array
    {
        return [
            'posting_number' => $number, 'status' => $status, 'created_at' => $createdAt,
            'products' => array_map(static fn (array $p): array => ['sku' => $p[0], 'offer_id' => 'o', 'quantity' => $p[1], 'price' => $p[2], 'currency_code' => 'RUB'], $products),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function wbRow(string $srid, string $doc, int $quantity, int $price): array
    {
        return ['docTypeName' => $doc, 'quantity' => $quantity, 'retailPriceWithDisc' => $price, 'nmId' => 245560011, 'techSize' => 'M', 'srid' => $srid, 'orderDt' => '2026-11-11T09:00:00Z'];
    }

    /**
     * @param array<string, array<string, mixed>> $rows source_key → payload
     */
    private function facts(string $companyId, string $cabinet, string $resource, string $day, int $revision, array $rows): void
    {
        $period = ['company' => $companyId, 'connection' => $cabinet, 'resource' => $resource, 'period' => $day];
        foreach ($rows as $key => $row) {
            $this->connection->executeStatement(
                'INSERT INTO sf_fact (id, company_id, connection_ref, resource_type, period_key, source_key, payload_hash, payload, first_revision, last_seen_revision, created_at)
                 VALUES (gen_random_uuid(), :company, :connection, :resource, :period, :key, md5(:payload), CAST(:payload AS jsonb), :revision, :revision, now())',
                $period + ['key' => $key, 'payload' => json_encode($row, \JSON_THROW_ON_ERROR), 'revision' => $revision],
            );
        }
        $this->connection->executeStatement(
            'INSERT INTO sf_period (id, company_id, connection_ref, resource_type, period_key, current_revision, fact_count, updated_at)
             VALUES (gen_random_uuid(), :company, :connection, :resource, :period, :revision, :count, now())
             ON CONFLICT (company_id, connection_ref, resource_type, period_key) DO UPDATE SET current_revision = EXCLUDED.current_revision, fact_count = EXCLUDED.fact_count',
            $period + ['revision' => $revision, 'count' => \count($rows)],
        );
    }

    private function lines(string $companyId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM mord_line WHERE company_id = ?', [$companyId]);
    }

    private function facade(): MarketplaceOrdersFacadeInterface
    {
        $c = self::getContainer();

        return new MarketplaceOrdersFacade($this->connection, $c->get(MarketplaceRawFactsFacadeInterface::class), $c->get(OrdersStore::class));
    }

    /**
     * @param array<string, string> $options
     */
    private function translate(array $options = []): string
    {
        $c = self::getContainer();
        $tester = new CommandTester(new TranslateOrdersCommand($c->get(MarketplaceRawFactsFacadeInterface::class), $c->get(OrdersStore::class), $c->get(Connection::class), new NullLogger()));
        $tester->execute($options);

        return $tester->getDisplay();
    }

    private function healthCheck(): int
    {
        $c = self::getContainer();

        return (new CommandTester(new OrdersHealthCheckCommand($c->get(MarketplaceRawFactsFacadeInterface::class), $c->get(OrdersStore::class), new NullLogger())))->execute([]);
    }
}
