<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Document;

use App\Balance\Api\Request\BalanceDocumentSaveRequest;
use App\Balance\Api\Response\BalanceDocumentSaved;
use App\Balance\Application\SaveBalanceDocumentAction;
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
#[Route('/api/balance/documents/{id}', name: 'api_balance_documents_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class UpdateBalanceDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly SaveBalanceDocumentAction $save,
    ) {
    }

    #[OA\Put(summary: 'Изменить черновик документа баланса, при post — сразу провести', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceDocumentSaveRequest::class)))]
    #[OA\Response(response: 200, description: 'Сохранён; отказ в проведении — в error', content: new OA\JsonContent(ref: new Model(type: BalanceDocumentSaved::class)))]
    #[OA\Response(response: 403, description: 'Нет права подготовки или проведения, документ уже проведён')]
    #[OA\Response(response: 404, description: 'Документ или счёт не найден')]
    #[OA\Response(response: 409, description: 'balance_conflict — документ изменён, ключ запроса занят другими данными')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — ошибки полей в fields, сумма, повтор счёта')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: BalanceDocumentSaveRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] BalanceDocumentSaveRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'prepare');

        return $this->json(($this->save)($companyId, $actor, $request, $id));
    }
}
