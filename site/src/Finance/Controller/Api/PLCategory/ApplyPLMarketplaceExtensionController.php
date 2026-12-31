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

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories/import/marketplace', name: 'api_finance_pl_categories_marketplace_apply', methods: ['POST'])]
final class ApplyPLMarketplaceExtensionController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ExtendPLTreeWithMarketplaceAction $extend,
    ) {
    }

    #[OA\Post(summary: 'Добавить статьи маркетплейса в «Базовое» дерево', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Что добавлено', content: new OA\JsonContent(ref: new Model(type: PLMarketplaceExtensionPlan::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — дерево дополнить нельзя')]
    public function __invoke(): JsonResponse
    {
        return $this->json(PLMarketplaceExtensionPlan::fromResult(($this->extend)((string) $this->activeCompany->getActiveCompany()->getId(), false)));
    }
}
