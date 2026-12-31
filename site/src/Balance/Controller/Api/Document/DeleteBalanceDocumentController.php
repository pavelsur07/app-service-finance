<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Document;

use App\Balance\Application\BalanceLedgerService;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/documents/{id}', name: 'api_balance_documents_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class DeleteBalanceDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly BalanceLedgerService $ledger,
    ) {
    }

    #[OA\Delete(summary: 'Удалить черновик документа баланса', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Удалён')]
    #[OA\Response(response: 404, description: 'Документ не найден')]
    #[OA\Response(response: 409, description: 'balance_conflict — документ изменён или проведён')]
    public function __invoke(string $id, #[MapQueryParameter(validationFailedStatusCode: 400)] int $version): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'prepare');
        $this->ledger->deleteDraft($companyId, $actor, $id, $version);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
