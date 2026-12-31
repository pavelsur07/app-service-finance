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
#[Route('/api/balance/accounts/{id}/restore', name: 'api_balance_accounts_restore', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class RestoreBalanceAccountController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly BalanceStructureService $structure,
    ) {
    }

    #[OA\Post(summary: 'Вернуть счёт из архива', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Готово; повтор ничего не меняет')]
    #[OA\Response(response: 404, description: 'Счёт не найден')]
    #[OA\Response(response: 422, description: 'Статья счёта в архиве')]
    public function __invoke(string $id): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');
        $this->structure->archiveAccount($companyId, $actor, $id, false);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
