<?php

declare(strict_types=1);

namespace App\Marketplace\Controller\Inventory;

use App\Company\Security\ModuleAccess;
use App\Marketplace\Inventory\Infrastructure\Export\InventoryCostXlsExporter;
use App\Marketplace\Inventory\Infrastructure\Query\InventoryCostListingQuery;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/marketplace/inventory/export-cost-price', name: 'marketplace_inventory_export_cost_price', methods: ['GET'])]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class InventoryExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly InventoryCostListingQuery $query,
        private readonly InventoryCostXlsExporter $exporter,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(Request $request): StreamedResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $today = $this->clock->now();
        $marketplace = $request->query->getString('marketplace');
        $listings = $this->query->listingsQueryBuilder(
            $companyId,
            '' === $marketplace ? null : $marketplace,
            trim($request->query->getString('q')),
            $today,
        );
        $date = $today->format('Y-m-d');

        return new StreamedResponse(
            fn () => $this->exporter->write($listings->executeQuery()->iterateAssociative(), 'php://output'),
            headers: [
                'Content-Type' => 'application/vnd.ms-excel',
                'Content-Disposition' => HeaderUtils::makeDisposition(
                    HeaderUtils::DISPOSITION_ATTACHMENT,
                    "Себестоимость_{$date}.xls",
                    "inventory-cost_{$date}.xls",
                ),
                'Cache-Control' => 'private, no-store',
            ],
        );
    }
}
