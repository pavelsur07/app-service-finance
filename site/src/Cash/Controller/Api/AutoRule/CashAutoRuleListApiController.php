<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleListRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRuleListResponse;
use App\Cash\Http\CashAutoRuleListPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Список автоправил для острова: фильтры, поиск и страницы — как в адресе страницы списка, 50 на страницу.
 * Права как у страницы — ROLE_USER.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[Route('/api/cash/auto-rules', name: 'api_cash_auto_rule_list', methods: ['GET'])]
final class CashAutoRuleListApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRuleListPage $listPage,
    ) {
    }

    #[OA\Get(summary: 'Автоправила ДДС активной компании', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница правил', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleListResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 422, description: 'Неверный период: {error: {code: invalid_filter, message}}')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] CashAutoRuleListRequest $request = new CashAutoRuleListRequest(),
    ): JsonResponse {
        $view = $this->listPage->build(
            $this->companyService->getActiveCompany(),
            category: $request->category,
            includeChildren: $request->includeChildren,
            action: $request->action,
            operationType: $request->operationType,
            status: $request->status,
            q: $request->q,
            page: (int) ($request->page ?? 1),
            from: (string) $request->from,
            to: (string) $request->to,
        );

        return $this->json(CashAutoRuleListResponse::fromView($view, $this->isGranted(ModuleAccess::FINANCE_WRITE))->toArray());
    }
}
