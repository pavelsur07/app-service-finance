<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionListRequest;
use App\Cash\Api\Response\CashTransactionListResponse;
use App\Cash\Infrastructure\Query\CashTransactionListQuery;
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
 * Страница операций ДДС для React-острова: те же фильтры, что у HTML-страницы и экспорта.
 * Неверный ввод — 422 `validation_failed` с `fields` (CashExceptionListener).
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transactions', name: 'api_cash_transaction_list', methods: ['GET'])]
final class CashTransactionListController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionListQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Список операций ДДС активной компании', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница операций', content: new OA\JsonContent(ref: new Model(type: CashTransactionListResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверные фильтры: {error: {code: validation_failed, message, fields}}')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] CashTransactionListRequest $request = new CashTransactionListRequest(),
    ): JsonResponse {
        $company = $this->companyService->getActiveCompany();

        return $this->json($this->query->page($company, $request)->toArray());
    }
}
