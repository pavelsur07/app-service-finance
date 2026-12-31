<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Document;

use App\Balance\Api\Request\BalanceDocumentSaveRequest;
use App\Balance\Api\Request\BalanceReversalRequest;
use App\Balance\Application\BalanceLedgerService;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/documents/{id}/reverse', name: 'api_balance_documents_reverse', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class ReverseBalanceDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly BalanceLedgerService $ledger,
    ) {
    }

    #[OA\Post(summary: 'Провести сторно документа баланса', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceReversalRequest::class)))]
    #[OA\Response(response: 201, description: 'Проведено; id сторнирующего документа', content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid')]))]
    #[OA\Response(response: 404, description: 'Документ не найден')]
    #[OA\Response(response: 409, description: 'balance_conflict — уже сторнирован другим запросом, период закрыт')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — ошибки полей в fields или причина отказа в message')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: BalanceDocumentSaveRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] BalanceReversalRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'post');

        return $this->json(['id' => $this->ledger->reverse($companyId, $actor, $id, $request->date, $request->reason, $request->requestKey)], JsonResponse::HTTP_CREATED);
    }
}
