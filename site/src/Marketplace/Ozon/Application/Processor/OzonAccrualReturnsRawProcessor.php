<?php

declare(strict_types=1);

namespace App\Marketplace\Ozon\Application\Processor;

use App\Company\Entity\Company;
use App\Marketplace\Application\Processor\MarketplaceRawProcessorInterface;
use App\Marketplace\Application\Service\MarketplaceCostPriceResolver;
use App\Marketplace\Entity\MarketplaceReturn;
use App\Marketplace\Enum\MarketplaceRawFormat;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Enum\StagingRecordType;
use App\Marketplace\Ozon\Application\Service\OzonAccrualRecordKey;
use App\Marketplace\Ozon\Application\Service\OzonListingEnsureService;
use App\Marketplace\Ozon\Domain\OzonByDaySaleBasis;
use App\Marketplace\Repository\MarketplaceReturnRepository;
use App\Marketplace\Repository\MarketplaceSaleRepository;
use App\Shared\Infrastructure\Performance\PerformanceRecorder;
use App\Shared\Infrastructure\Performance\PerformanceStage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Возвраты из начислений Ozon `/v1/finance/accrual/by-day`.
 *
 * Возврат — это POSTING с отрицательным `sale_amount`, а не отдельная
 * `accrued_category`. Установлено сверкой с месячным отчётом «Реализация» за
 * июнь 2026: 77 строк, сумма сошлась с возвратами «Реализации» точно.
 *
 * Ловушка знаков: у возврата отрицательны и `sale_amount`, и `seller_price`,
 * поэтому их частное даёт **+1**. Признак возврата — знак `sale_amount`, а не
 * знак вычисленного количества.
 *
 * Количество берётся из поля `quantity` товара (у возврата оно положительное),
 * если Ozon его прислал; иначе выводится как `sale_amount / seller_price`.
 * Причина та же, что у продаж (`OzonAccrualSalesRawProcessor`): `sale_amount`
 * бывает больше цены продавца, и частное тогда нецелое.
 */
final class OzonAccrualReturnsRawProcessor implements MarketplaceRawProcessorInterface
{
    private const MONEY_SCALE = 2;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OzonListingEnsureService $listingEnsureService,
        private readonly MarketplaceReturnRepository $returnRepository,
        private readonly MarketplaceSaleRepository $saleRepository,
        private readonly MarketplaceCostPriceResolver $costPriceResolver,
        private readonly LoggerInterface $logger,
        private readonly PerformanceRecorder $performance = new PerformanceRecorder(),
    ) {
    }

    public function supports(string|StagingRecordType $type, MarketplaceType $marketplace, string $kind = '', ?MarketplaceRawFormat $format = null): bool
    {
        return StagingRecordType::RETURN === $type
            && MarketplaceType::OZON === $marketplace
            && MarketplaceRawFormat::OZON_ACCRUAL_BY_DAY === $format;
    }

    public function process(string $companyId, string $rawDocId): int
    {
        throw new \LogicException(sprintf('%s обрабатывает только батчи: используйте processBatch().', self::class));
    }

    public function processBatch(
        string $companyId,
        MarketplaceType $marketplace,
        array $rawRows,
        ?string $rawDocId = null,
    ): void {
        if ([] === $rawRows) {
            return;
        }

        $company = $this->em->find(Company::class, $companyId);
        if (!$company instanceof Company) {
            throw new \RuntimeException('Company not found: '.$companyId);
        }

        // Диагностика M1: извлечение записей из строк by-day — source normalization.
        $normalizeStartedAt = $this->performance->start();
        $returns = [];
        foreach ($rawRows as $row) {
            foreach ($this->extractReturns($row) as $return) {
                $returns[] = $return;
            }
        }
        $this->performance->add(PerformanceStage::SourceNormalize, $normalizeStartedAt, rows: count($returns));

        if ([] === $returns) {
            return;
        }

        $listings = $this->listingEnsureService->ensureListings(
            $company,
            array_fill_keys(array_column($returns, 'sku'), null),
        );

        $stamps = $this->returnRepository->getAccrualStamps(
            $companyId,
            OzonAccrualRecordKey::probeKeys($returns),
        );

        $suffixedCount = 0;
        $claimedCount = 0;
        foreach ($returns as $return) {
            $day = $return['date']->format('Y-m-d');
            $decision = OzonAccrualRecordKey::decide($return['externalId'], $return['accrualId'], $day, $return['refund'], $stamps);

            if (OzonAccrualRecordKey::CLAIM_LEGACY === $decision['action']) {
                // Историческая запись принадлежит этому начислению: ставим метку (метаданные, не суммы), новую запись не создаём.
                $this->returnRepository->claimLegacyRecord($companyId, $decision['key'], $return['accrualId']);
                $stamps[$decision['key']] = ['accrualId' => $return['accrualId'], 'date' => $stamps[$decision['key']]['date'], 'amount' => $stamps[$decision['key']]['amount']];
                ++$claimedCount;

                continue;
            }

            if (OzonAccrualRecordKey::INSERT !== $decision['action']) {
                continue;
            }

            $externalId = $decision['key'];

            $listing = $listings[$return['sku']] ?? null;
            if (null === $listing) {
                $this->logger->warning('[Ozon by-day] listing not found for return', [
                    'external_id' => $return['externalId'],
                    'sku' => $return['sku'],
                ]);
                continue;
            }

            $entity = new MarketplaceReturn(
                Uuid::uuid4()->toString(),
                $company,
                $listing,
                MarketplaceType::OZON,
            );

            $entity->setExternalReturnId($externalId);
            $entity->setReturnDate($return['date']);
            $entity->setQuantity($return['quantity']);
            $entity->setRefundAmount($return['refund']);
            // Исходная продажа даёт себестоимость, которую надо сторнировать.
            // Не нашлась — резолвер посчитает по дате возврата, это хуже, но
            // лучше, чем ничего.
            $sale = $this->saleRepository->findByMarketplaceOrderAndSku(
                $company,
                MarketplaceType::OZON,
                $return['saleExternalId'],
                $return['sku'],
            );

            $entity->setCostPrice($this->costPriceResolver->resolveForReturn($listing, $sale, $return['raw'], $return['date']));

            // Ссылка на продажу — то же поле и тот же механизм, что у WB: она
            // уже найдена выше ради себестоимости, и без неё связь возврата с
            // исходным отправлением существует только внутри этого метода.
            if (null !== $sale) {
                $entity->setSale($sale);
            }
            $entity->setRawData($return['raw']);
            if (null !== $rawDocId) {
                $entity->setRawDocumentId($rawDocId);
            }

            $this->em->persist($entity);
            if ($externalId !== $return['externalId']) {
                ++$suffixedCount;
            }
            $stamps[$externalId] = ['accrualId' => $return['accrualId'], 'date' => $day, 'amount' => $return['refund']];
        }

        $this->em->flush();

        if ($claimedCount > 0) {
            $this->logger->info('[Ozon by-day] historical returns got an accrual marker', ['company_id' => $companyId, 'count' => $claimedCount]);
        }

        if ($suffixedCount > 0) {
            // Объём наблюдаем: рост числа «вторых начислений» одного дня сигнализирует о переоформлении, а не о нескольких единицах.
            $this->logger->info('[Ozon by-day] returns recorded under suffixed keys (several accruals of one posting on one day)', [
                'company_id' => $companyId,
                'count' => $suffixedCount,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<array{externalId: string, accrualId: string, saleExternalId: string, sku: string, date: \DateTimeImmutable, quantity: int, refund: string, raw: array<string, mixed>}>
     */
    private function extractReturns(array $row): array
    {
        $accrualId = (string) ($row['accrual_id'] ?? '');
        $rawDate = $row['date'] ?? null;

        if ('' === $accrualId || !is_string($rawDate)) {
            return [];
        }

        // Номер отправления общий у продажи и её возврата — по нему возврат
        // находит исходную продажу и отражает ТУ ЖЕ себестоимость. Без этого
        // при изменении себестоимости между продажей и возвратом ОПиУ сторнирует
        // не ту сумму.
        $unitNumber = $row['unit_number'] ?? null;
        $postingRef = is_string($unitNumber) && '' !== trim($unitNumber) ? trim($unitNumber) : $accrualId;

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate);
        if (false === $date) {
            return [];
        }

        $products = $row['posting']['products'] ?? null;
        if (!is_array($products)) {
            return [];
        }

        $returns = [];

        foreach ($products as $index => $product) {
            if (!is_array($product)) {
                continue;
            }

            $commission = $product['commission'] ?? [];
            $saleAmount = $commission['sale_amount']['amount'] ?? null;
            $salePrice = $commission['sale_price']['amount'] ?? null;
            $sellerPrice = $commission['seller_price']['amount'] ?? null;

            if (!is_numeric($saleAmount) || !is_numeric($salePrice) || !is_numeric($sellerPrice)) {
                continue;
            }

            // Не возврат: положительная выручка обрабатывается процессором продаж.
            if ((float) $saleAmount >= 0) {
                continue;
            }

            // С 01.12.2026 sale_amount — цена после СПП; база возврата та же, что у продажи (OzonByDaySaleBasis).
            $saleAmount = OzonByDaySaleBasis::revenue($commission, $product['quantity'] ?? null) ?? $saleAmount;
            $quantity = $this->quantity((float) $saleAmount, (float) $sellerPrice, $product['quantity'] ?? null, $accrualId);
            if (null === $quantity) {
                continue;
            }

            $sku = (string) ($product['sku'] ?? '');
            if ('' === $sku) {
                $this->logger->warning('[Ozon by-day] product without sku, return skipped', [
                    'accrual_id' => $accrualId,
                ]);
                continue;
            }

            $returns[] = [
                'externalId' => sprintf('ozon-accrual-%s-return-product-%d', $postingRef, $index),
                'accrualId' => $accrualId,
                'saleExternalId' => OzonAccrualSalesRawProcessor::externalId($postingRef, $index),
                'sku' => $sku,
                'date' => $date,
                'quantity' => $quantity,
                // База продавца, как у легаси-строк в этой же таблице: сверка
                // за июнь сошлась точно — marketplace_returns.refund_amount
                // 204 911.00 на 77 строках против суммы |sale_amount| по
                // возвратам 204 911 на тех же 77. Сумма хранится положительной.
                'refund' => $this->money(abs((float) $saleAmount)),
                'raw' => [OzonAccrualRecordKey::ACCRUAL_MARKER => $accrualId] + $product,
            ];
        }

        return $returns;
    }

    private function quantity(float $saleAmount, float $sellerPrice, mixed $declared, string $accrualId): ?int
    {
        if (is_int($declared) && $declared >= 1) {
            $refund = abs($saleAmount);
            if (0 !== bccomp($this->money(round($refund / $declared, self::MONEY_SCALE) * $declared), $this->money($refund), self::MONEY_SCALE)) {
                $this->logger->warning('[Ozon by-day] sale_amount is not divisible by quantity, return skipped', [
                    'accrual_id' => $accrualId,
                    'quantity' => $declared,
                    'sale_amount' => $this->money($saleAmount),
                ]);

                return null;
            }

            return $declared;
        }

        if (0.0 === $sellerPrice) {
            return null;
        }

        // Обе величины отрицательны, поэтому частное уже положительное.
        $raw = $saleAmount / $sellerPrice;
        $rounded = (int) round($raw);

        if ($rounded < 1) {
            $this->logger->warning('[Ozon by-day] non-integer quantity, return skipped', [
                'accrual_id' => $accrualId,
                'ratio' => $raw,
            ]);

            return null;
        }

        // Проверка в деньгах, а не допуском на частное: количество сторнирует
        // себестоимость, и допуск 0.001 на ratio позволил бы вернуть на склад
        // не то число единиц, что было продано. Инвариант — seller_price *
        // quantity = sale_amount в копейках.
        if (0 !== bccomp($this->money($sellerPrice * $rounded), $this->money($saleAmount), self::MONEY_SCALE)) {
            $this->logger->warning('[Ozon by-day] non-integer quantity, return skipped', [
                'accrual_id' => $accrualId,
                'ratio' => $raw,
                'seller_price' => $this->money($sellerPrice),
                'sale_amount' => $this->money($saleAmount),
            ]);

            return null;
        }

        return $rounded;
    }

    private function money(float $value): string
    {
        return number_format($value, self::MONEY_SCALE, '.', '');
    }
}
