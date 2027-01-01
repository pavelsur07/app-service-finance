<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\History;

use App\Balance\Infrastructure\Query\BalanceHistoryQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/history/{type}/{id}', name: 'api_balance_history', methods: ['GET'])]
final readonly class HistoryController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private BalanceHistoryQuery $history)
    {
    }

    #[OA\Get(summary: 'История изменений', tags: ['Balance'])]
    #[OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Response(response: 200, description: 'История изменений')]
    public function __invoke(Request $request, string $type, string $id): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->access->actor($companyId);

        return new JsonResponse($this->history->page($companyId, $type, $id, $request->query->getInt('page', 1)));
    }
}
