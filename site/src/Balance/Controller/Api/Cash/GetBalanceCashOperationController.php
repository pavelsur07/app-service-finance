<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Cash;

use App\Balance\Api\Response\BalanceCashOperation;
use App\Balance\Application\CashOperationView;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/cash/operations/{id}', name: 'api_balance_cash_operation', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class GetBalanceCashOperationController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly CashOperationView $operation,
    ) {
    }

    #[OA\Get(summary: 'Операция ДДС: состояние, проводка и назначения', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Операция', content: new OA\JsonContent(ref: new Model(type: BalanceCashOperation::class)))]
    #[OA\Response(response: 404, description: 'balance_not_found — операции нет в компании')]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    public function __invoke(string $id): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json($this->operation->view($companyId, $id));
    }
}
