<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLMarketplaceExtensionPlan;
use App\Finance\Application\Action\ExtendPLTreeWithMarketplaceAction;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-categories/import/marketplace', name: 'api_finance_pl_categories_marketplace_preview', methods: ['GET'])]
final class GetPLMarketplaceExtensionController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ExtendPLTreeWithMarketplaceAction $extend,
    ) {
    }

    #[OA\Get(summary: 'Что добавят статьи маркетплейса', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'План дополнения «Базового» дерева', content: new OA\JsonContent(ref: new Model(type: PLMarketplaceExtensionPlan::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — дерево дополнить нельзя')]
    public function __invoke(): JsonResponse
    {
        return $this->json(PLMarketplaceExtensionPlan::fromResult(($this->extend)((string) $this->activeCompany->getActiveCompany()->getId(), true)));
    }
}
