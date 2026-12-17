<?php

declare(strict_types=1);

namespace App\Marketplace\Controller\Inventory;

use App\Company\Security\ModuleAccess;
use App\Marketplace\Entity\MarketplaceListingBarcode;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Inventory\Application\DTO\InventoryListingFilter;
use App\Marketplace\Ozon\Infrastructure\Api\OzonProductBarcodeFetcher;
use App\Marketplace\Repository\MarketplaceListingBarcodeRepository;
use App\Marketplace\Repository\MarketplaceListingRepository;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/marketplace/inventory')]
#[IsGranted('ROLE_USER')]
final class InventorySyncSingleBarcodeController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly MarketplaceListingRepository $listingRepository,
        private readonly MarketplaceListingBarcodeRepository $barcodeRepository,
        private readonly OzonProductBarcodeFetcher $barcodeFetcher,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/{id}/sync-barcode', name: 'marketplace_inventory_sync_barcode_single', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function __invoke(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();

        $listing = $this->listingRepository->findByIdAndCompany($id, $companyId);

        if (null === $listing) {
            throw $this->createNotFoundException('Листинг не найден.');
        }

        if (!$this->isCsrfTokenValid('marketplace_inventory_sync_barcode_single'.$id, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        $returnParams = InventoryListingFilter::returnParams((string) $request->headers->get('referer', ''));
        if (MarketplaceType::OZON !== $listing->getMarketplace()) {
            $this->addFlash('warning', 'Синхронизация баркодов доступна только для Ozon.');

            return $this->redirectToRoute('marketplace_inventory_index', $returnParams);
        }

        $sku = $listing->getMarketplaceSku();
        $skuToData = $this->barcodeFetcher->fetchProductDataBySkus($companyId, [$sku]);

        if (empty($skuToData) || empty($skuToData[$sku])) {
            $this->addFlash('warning', sprintf(
                'SKU %s не найден в Ozon API. Возможно товар удалён или является уценённым.',
                $sku,
            ));

            return $this->redirectToRoute('marketplace_inventory_index', $returnParams);
        }

        $data = $skuToData[$sku];
        $created = 0;

        // Обновляем supplier_sku если не заполнен
        $offerId = $data['offer_id'] ?? null;
        if (null !== $offerId && '' !== $offerId && null === $listing->getSupplierSku()) {
            $listing->setSupplierSku($offerId);
        }

        // Сохраняем новые баркоды
        foreach ($data['barcodes'] as $barcode) {
            if ('' === $barcode) {
                continue;
            }

            if ($this->barcodeRepository->existsForCompanyAndMarketplace($companyId, MarketplaceType::OZON, $barcode)) {
                continue;
            }

            $this->em->persist(new MarketplaceListingBarcode(
                Uuid::uuid4()->toString(),
                $listing,
                $companyId,
                MarketplaceType::OZON->value,
                $barcode,
            ));
            ++$created;
        }

        $this->em->flush();

        if ($created > 0) {
            $this->addFlash('success', sprintf(
                'Баркод для SKU %s успешно получен.',
                $sku,
            ));
        } else {
            $this->addFlash('info', sprintf(
                'Баркод для SKU %s уже актуален.',
                $sku,
            ));
        }

        return $this->redirectToRoute('marketplace_inventory_index', $returnParams);
    }
}
