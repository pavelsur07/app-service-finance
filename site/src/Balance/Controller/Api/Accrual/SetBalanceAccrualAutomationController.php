<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Accrual;

use App\Balance\Api\Request\BalanceAccrualAutomationRequest;
use App\Balance\Api\Request\BalanceDocumentSaveRequest;
use App\Balance\Api\Response\BalanceCashRevision;
use App\Balance\Application\AccrualSettings;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accruals/automation', name: 'api_balance_accruals_automation', methods: ['POST'])]
final class SetBalanceAccrualAutomationController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly AccrualSettings $accruals,
    ) {
    }

    #[OA\Post(summary: 'Включить начисления с месяца или остановить', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Готово', content: new OA\JsonContent(ref: new Model(type: BalanceCashRevision::class)))]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceAccrualAutomationRequest::class)))]
    #[OA\Response(response: 409, description: 'balance_conflict — настройки или документы изменились')]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — причина отказа')]
    public function __invoke(#[MapRequestPayload(serializationContext: BalanceDocumentSaveRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] BalanceAccrualAutomationRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json(new BalanceCashRevision($this->accruals->start($companyId, $actor, $request->revision, $request->month())));
    }
}
