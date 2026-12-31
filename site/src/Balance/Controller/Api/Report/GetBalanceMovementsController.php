<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Report;

use App\Balance\Api\Response\BalanceMovementsView;
use App\Balance\Infrastructure\Http\LedgerPeriod;
use App\Balance\Infrastructure\Query\MovementsPageQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/movements', name: 'api_balance_movements', methods: ['GET'])]
final class GetBalanceMovementsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly MovementsPageQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Остатки и обороты счетов за период', tags: ['Balance'])]
    #[OA\Parameter(name: 'from', in: 'query', description: 'По умолчанию начало текущего месяца по Москве', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'to', in: 'query', description: 'По умолчанию сегодня по Москве', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Response(response: 200, description: 'Движения', content: new OA\JsonContent(ref: new Model(type: BalanceMovementsView::class)))]
    #[OA\Response(response: 422, description: 'balance_validation_failed — неверная дата или начало позже окончания')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $permissions = $this->access->permissions($companyId);

        return $this->json($this->query->view($companyId, LedgerPeriod::fromQuery($request->query), $permissions['manage']));
    }
}
