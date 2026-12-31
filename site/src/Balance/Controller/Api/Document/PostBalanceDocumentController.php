<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Document;

use App\Balance\Api\Request\BalanceDocumentPostRequest;
use App\Balance\Api\Request\BalanceDocumentSaveRequest;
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
#[Route('/api/balance/documents/{id}/post', name: 'api_balance_documents_post', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class PostBalanceDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly BalanceLedgerService $ledger,
    ) {
    }

    #[OA\Post(summary: 'Провести сохранённый черновик без права его менять', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceDocumentPostRequest::class)))]
    #[OA\Response(response: 204, description: 'Проведён')]
    #[OA\Response(response: 404, description: 'Документ не найден')]
    #[OA\Response(response: 409, description: 'balance_conflict — документ изменён, период закрыт, расчёт корректировки устарел')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — причина отказа в message')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: BalanceDocumentSaveRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] BalanceDocumentPostRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'post');
        $this->ledger->post($companyId, $actor, $id, $request->version, $request->confirmZero);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
