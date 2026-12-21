<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutListings;
use App\MarketplaceEconomics\Infrastructure\Xlsx\SelfBuyoutTemplateXlsx;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Шаблон xlsx для загрузки отметок самовыкупа: заголовки, активные товары компании, подсказка. */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-economics/self-buyouts/template', name: 'api_marketplace_economics_self_buyouts_template', methods: ['GET'])]
final class SelfBuyoutTemplateController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SelfBuyoutListings $listings,
        private readonly SelfBuyoutTemplateXlsx $template,
    ) {
    }

    #[OA\Get(summary: 'Шаблон файла отметок самовыкупа', tags: ['MarketplaceEconomics'])]
    #[OA\Response(response: 200, description: 'Файл xlsx', content: new OA\MediaType(mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function __invoke(): BinaryFileResponse
    {
        return $this->template->response($this->listings->active((string) $this->activeCompany->getActiveCompany()->getId()));
    }
}
