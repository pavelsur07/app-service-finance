<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Account;

use App\Balance\Application\BalanceStructureService;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accounts/{id}', name: 'api_balance_accounts_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class DeleteBalanceAccountController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly BalanceStructureService $structure,
    ) {
    }

    #[OA\Delete(summary: 'Удалить счёт, на который не ссылался ни один документ', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Удалён')]
    #[OA\Response(response: 404, description: 'Счёт не найден')]
    #[OA\Response(response: 422, description: 'Счёт использован в документах')]
    public function __invoke(string $id): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');
        $this->structure->deleteAccount($companyId, $actor, $id);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
