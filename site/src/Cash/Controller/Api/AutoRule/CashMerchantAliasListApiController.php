<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashMerchantAliasListRequest;
use App\Cash\Api\Response\AutoRule\CashMerchantAliasListResponse;
use App\Cash\Http\CashMerchantAliasListPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Привязки продавцов в выписках, 25 на страницу; `?transaction` подставляет название продавца операции. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/auto-rules/merchant-aliases', name: 'api_cash_auto_rule_merchant_aliases', methods: ['GET'])]
final class CashMerchantAliasListApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashMerchantAliasListPage $listPage,
    ) {
    }

    #[OA\Get(summary: 'Привязки продавцов в выписках', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Привязки', content: new OA\JsonContent(ref: new Model(type: CashMerchantAliasListResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Операция из transaction не найдена у компании: {error: {code: not_found, message: «Операция не найдена.»}}')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] CashMerchantAliasListRequest $request = new CashMerchantAliasListRequest(),
    ): JsonResponse {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $transaction = (string) $request->transaction;
        $merchant = '' === $transaction ? '' : $this->listPage->merchantOf($companyId, $transaction);

        return $this->json(CashMerchantAliasListResponse::fromView(
            $this->listPage->build($companyId, max(1, (int) $request->page)),
            $merchant,
            $this->isGranted(ModuleAccess::FINANCE_WRITE),
        )->toArray());
    }
}
