<?php

declare(strict_types=1);

namespace App\Tests\Unit\Marketplace\Ozon\Application\Processor;

use App\Company\Entity\Company;
use App\Marketplace\Application\Service\MarketplaceCostPriceResolver;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Entity\MarketplaceReturn;
use App\Marketplace\Entity\MarketplaceSale;
use App\Marketplace\Enum\MarketplaceRawFormat;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Enum\StagingRecordType;
use App\Marketplace\Inventory\CostPriceResolverInterface;
use App\Marketplace\Ozon\Application\Processor\OzonAccrualReturnsRawProcessor;
use App\Marketplace\Ozon\Application\Service\OzonListingEnsureService;
use App\Marketplace\Repository\MarketplaceListingRepository;
use App\Marketplace\Repository\MarketplaceReturnRepository;
use App\Marketplace\Repository\MarketplaceSaleRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Возвраты из by-day. Возврат — это POSTING с отрицательным sale_amount;
 * установлено сверкой с «Реализацией» за июнь: 77 строк, суммы сошлись точно.
 */
final class OzonAccrualReturnsRawProcessorTest extends TestCase
{
    private const COMPANY_ID = 'company-1';
    private const RAW_DOC_ID = '11111111-1111-4111-8111-111111111111';

    /** @var array<int, array{externalId: string, quantity: int, refund: string, sale: MarketplaceSale|null}> */
    private array $persisted = [];

    /** @var list<array{string, string}> */
    private array $claimed = [];

    public function testRefundAmountIsPositiveAndUsesSellerBasis(): void
    {
        // Та же база, что у легаси-строк в этой таблице: сверка за июнь сошлась
        // точно — 204 911.00 против суммы |sale_amount| 204 911 на 77 строках.
        // Сумма хранится положительной: знак несёт сам факт возврата.
        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertCount(1, $this->persisted);
        self::assertSame('2647.00', $this->persisted[0]['refund']);
        self::assertSame(1, $this->persisted[0]['quantity']);
    }

    /** С 01.12.2026 sale_amount — цена после СПП: возврат в той же базе, что продажа, — |seller_price × quantity|. */
    public function testDecemberFormatRefundIsSellerPriceTimesQuantity(): void
    {
        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [json_decode((string) file_get_contents(__DIR__.'/../../../../../Fixtures/Marketplace/Ozon/accrual_by_day_december_cases.json'), true, 512, \JSON_THROW_ON_ERROR)['accruals'][1]], self::RAW_DOC_ID);

        self::assertCount(1, $this->persisted);
        self::assertSame('7000.00', $this->persisted[0]['refund']);
        self::assertSame(1, $this->persisted[0]['quantity']);
    }

    public function testQuantityIsPositiveDespiteBothValuesBeingNegative(): void
    {
        // Ловушка: у возврата отрицательны и sale_amount, и seller_price,
        // их частное даёт +1. Количество обязано остаться положительным.
        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertGreaterThan(0, $this->persisted[0]['quantity']);
    }

    public function testDeclaredQuantityKeepsReturnWhenAmountExceedsSellerPrice(): void
    {
        // Возврат продажи, где Ozon взял в выручку цену покупателя (233) выше цены продавца (193):
        // частное 1.207 отбрасывало возврат так же, как продажу 09.09.2026.
        $row = $this->returnRow();
        $row['posting']['products'][0]['quantity'] = 1;
        $row['posting']['products'][0]['commission']['sale_amount']['amount'] = '-233';
        $row['posting']['products'][0]['commission']['sale_price']['amount'] = '-233';
        $row['posting']['products'][0]['commission']['seller_price']['amount'] = '-193';

        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$row], self::RAW_DOC_ID);

        self::assertCount(1, $this->persisted);
        self::assertSame(1, $this->persisted[0]['quantity']);
        self::assertSame('233.00', $this->persisted[0]['refund']);
    }

    public function testDeclaredQuantityThatDoesNotDivideRefundIsSkipped(): void
    {
        $row = $this->returnRow();
        $row['posting']['products'][0]['quantity'] = 3;
        $row['posting']['products'][0]['commission']['sale_amount']['amount'] = '-1000.00';

        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$row], self::RAW_DOC_ID);

        self::assertSame([], $this->persisted);
    }

    public function testAmountsThatDoNotMultiplyBackAreSkippedNotRounded(): void
    {
        // Зеркало регрессии из продаж. Частное 1.0005 попадало в прежний допуск
        // 0.001 и давало quantity = 1: возврат сторнировал бы себестоимость не
        // того числа единиц, что было продано.
        $row = $this->returnRow();
        $row['posting']['products'][0]['commission']['sale_amount']['amount'] = '-1000.50';
        $row['posting']['products'][0]['commission']['seller_price']['amount'] = '-1000.00';

        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$row], self::RAW_DOC_ID);

        self::assertSame([], $this->persisted);
    }

    public function testSaleRowIsIgnoredByReturnsProcessor(): void
    {
        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->saleRow()], self::RAW_DOC_ID);

        self::assertSame([], $this->persisted);
    }

    public function testRepeatedRunCreatesNoDuplicate(): void
    {
        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);
        $id = $this->persisted[0]['externalId'];

        $this->persisted = [];
        $this->processor([$id])->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertSame([], $this->persisted);
    }

    public function testAnotherReturnAccrualOfTheSamePostingOnTheSameDayIsAnIndependentReturn(): void
    {
        $first = $this->returnRow();
        $second = $this->returnRow();
        $second['accrual_id'] = 50000000098;
        $second['posting']['products'][0]['commission']['sale_amount']['amount'] = '-1000';
        $second['posting']['products'][0]['commission']['seller_price']['amount'] = '-1000';

        $this->processor()->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$first, $second], self::RAW_DOC_ID);

        // Разные суммы одного отправления в один день — два возврата (частичные возвраты), а не один.
        self::assertCount(2, $this->persisted);
        self::assertStringEndsWith('-acc50000000098', $this->persisted[1]['externalId']);
        self::assertSame('1000.00', $this->persisted[1]['refund']);
        self::assertSame('2647.00', $this->persisted[0]['refund']);
    }

    public function testHistoricalReturnOfTheSameDayWithDifferentAmountIsAnotherReturn(): void
    {
        $base = 'ozon-accrual-80000002-1002-1-return-product-0';

        // Случай «ИП Лазарева»: историческая запись 1 000 ₽, начисление 2 647 ₽ того же дня — другое событие.
        $this->processor(stamps: [$base => ['accrualId' => null, 'date' => '2026-06-01', 'amount' => '1000.00']])
            ->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertSame([], $this->claimed);
        self::assertCount(1, $this->persisted);
        self::assertSame($base.'-acc50000000002', $this->persisted[0]['externalId']);
    }

    public function testHistoricalReturnOfTheSameAmountIsClaimed(): void
    {
        $base = 'ozon-accrual-80000002-1002-1-return-product-0';

        $this->processor(stamps: [$base => ['accrualId' => null, 'date' => '2026-06-01', 'amount' => '2647.00']])
            ->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertSame([], $this->persisted);
        self::assertSame([[$base, '50000000002']], $this->claimed);
    }

    #[DataProvider('oldAccrualMarkers')]
    public function testReturnOfAnotherAccrualAndDayIsRecordedUnderSuffixedKey(?string $oldAccrual): void
    {
        $other = $this->returnRow();
        $other['accrual_id'] = 50000000098;
        $base = 'ozon-accrual-80000002-1002-1-return-product-0';

        $this->processor(stamps: [$base => ['accrualId' => $oldAccrual, 'date' => '2026-05-31', 'amount' => '2647.00']])
            ->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$other], self::RAW_DOC_ID);

        self::assertSame([$base.'-acc50000000098'], array_column($this->persisted, 'externalId'));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function oldAccrualMarkers(): iterable
    {
        yield 'историческая запись без метки' => [null];
        yield 'запись с меткой другого начисления' => ['50000000002'];
    }

    public function testSameReturnAccrualOfAnotherDayIsNotRecordedTwice(): void
    {
        $base = 'ozon-accrual-80000002-1002-1-return-product-0';

        $this->processor(stamps: [$base => ['accrualId' => '50000000002', 'date' => '2026-05-31', 'amount' => '2647.00']])
            ->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertSame([], $this->persisted);
    }

    public function testReturnLooksUpOriginalSaleByPostingNumber(): void
    {
        // Себестоимость возврата обязана сторнировать ТУ ЖЕ, что была у продажи.
        // Связь — номер отправления: он общий у продажи и её возврата, а
        // accrual_id у них разные.
        $lookedUp = null;
        $processor = $this->processor([], $lookedUp);
        $processor->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertNotNull($lookedUp);
        self::assertStringContainsString('-product-0', $lookedUp);
        self::assertStringNotContainsString('-return-', $lookedUp, 'Искать надо ключ продажи, а не возврата.');
    }

    public function testFoundSaleIsLinkedToTheReturn(): void
    {
        // Продажа уже найдена ради себестоимости; поле sale_id у возврата
        // существует, и WB-процессор его заполняет. Без ссылки связь возврата с
        // исходным отправлением живёт только внутри метода разбора.
        $sale = $this->createMock(MarketplaceSale::class);
        $lookedUp = null;

        $this->processor([], $lookedUp, $sale)
            ->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertCount(1, $this->persisted);
        self::assertSame($sale, $this->persisted[0]['sale']);
    }

    public function testReturnWithoutOriginalSaleStaysUnlinked(): void
    {
        // Продажи может не быть — например, она в периоде, который не грузили.
        // Придумывать ссылку нельзя.
        $lookedUp = null;

        $this->processor([], $lookedUp, null)
            ->processBatch(self::COMPANY_ID, MarketplaceType::OZON, [$this->returnRow()], self::RAW_DOC_ID);

        self::assertCount(1, $this->persisted);
        self::assertNull($this->persisted[0]['sale']);
    }

    public function testProcessorClaimsOnlyByDayReturns(): void
    {
        $processor = $this->processor();

        self::assertTrue($processor->supports(StagingRecordType::RETURN, MarketplaceType::OZON, '', MarketplaceRawFormat::OZON_ACCRUAL_BY_DAY));
        self::assertFalse($processor->supports(StagingRecordType::RETURN, MarketplaceType::OZON, '', MarketplaceRawFormat::OZON_TRANSACTION_LIST_V3));
        self::assertFalse($processor->supports(StagingRecordType::SALE, MarketplaceType::OZON, '', MarketplaceRawFormat::OZON_ACCRUAL_BY_DAY));
    }

    /**
     * @return array<string, mixed>
     */
    private function returnRow(): array
    {
        return $this->fixture()[1];
    }

    /**
     * @return array<string, mixed>
     */
    private function saleRow(): array
    {
        return $this->fixture()[0];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fixture(): array
    {
        $data = json_decode(
            (string) file_get_contents(__DIR__.'/../../../../../Fixtures/Marketplace/Ozon/accrual_by_day_cases.json'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        return $data['accruals'];
    }

    /**
     * @param list<string> $existingIds ключи возвратов, созданных этим же начислением (фикстура, 2026-06-01)
     * @param array<string, array{accrualId: ?string, date: string}> $stamps явные метки существующих возвратов
     */
    private function processor(array $existingIds = [], ?string &$lookedUpSaleId = null, ?MarketplaceSale $sale = null, array $stamps = []): OzonAccrualReturnsRawProcessor
    {
        $this->persisted = [];

        $company = (new \ReflectionClass(Company::class))->newInstanceWithoutConstructor();
        $this->setProperty($company, 'id', self::COMPANY_ID);

        $listing = (new \ReflectionClass(MarketplaceListing::class))->newInstanceWithoutConstructor();
        $this->setProperty($listing, 'id', 'listing-1');
        $this->setProperty($listing, 'company', $company);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($company);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof MarketplaceReturn) {
                $this->persisted[] = [
                    'externalId' => (string) $entity->getExternalReturnId(),
                    'quantity' => $entity->getQuantity(),
                    'refund' => $entity->getRefundAmount(),
                    'sale' => $entity->getSale(),
                ];
            }
        });

        $listings = (new \ReflectionClass(OzonListingEnsureService::class))->newInstanceWithoutConstructor();
        $listingRepository = $this->createMock(MarketplaceListingRepository::class);
        $listingRepository->method('findListingsBySkusIndexed')->willReturnCallback(
            static fn (Company $c, MarketplaceType $m, array $skus): array => array_fill_keys($skus, $listing),
        );
        $this->setProperty($listings, 'listingRepository', $listingRepository);

        $costPrice = (new \ReflectionClass(MarketplaceCostPriceResolver::class))->newInstanceWithoutConstructor();
        $inner = $this->createMock(CostPriceResolverInterface::class);
        $inner->method('resolve')->willReturn('0.00');
        $this->setProperty($costPrice, 'costPriceResolver', $inner);

        $returnRepository = $this->createMock(MarketplaceReturnRepository::class);
        $returnRepository->method('getAccrualStamps')->willReturn($stamps + array_map(
            static fn (): array => ['accrualId' => '50000000002', 'date' => '2026-06-01', 'amount' => '2647.00'],
            array_fill_keys($existingIds, true),
        ));

        $returnRepository->method('claimLegacyRecord')->willReturnCallback(function (string $companyId, string $externalId, string $accrualId): int {
            $this->claimed[] = [$externalId, $accrualId];

            return 1;
        });

        $saleRepository = $this->createMock(MarketplaceSaleRepository::class);
        $saleRepository->method('findByMarketplaceOrderAndSku')->willReturnCallback(
            function (Company $c, MarketplaceType $m, string $orderId, string $sku) use (&$lookedUpSaleId, $sale): ?MarketplaceSale {
                $lookedUpSaleId = $orderId;

                return $sale;
            },
        );

        return new OzonAccrualReturnsRawProcessor(
            $em,
            $listings,
            $returnRepository,
            $saleRepository,
            $costPrice,
            new NullLogger(),
        );
    }

    private function setProperty(object $object, string $property, mixed $value): void
    {
        (new \ReflectionProperty($object, $property))->setValue($object, $value);
    }
}
