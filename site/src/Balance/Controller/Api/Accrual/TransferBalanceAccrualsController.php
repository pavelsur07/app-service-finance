<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Accrual;

use App\Balance\Api\Request\BalanceCashTransferRequest;
use App\Balance\Api\Request\BalanceDocumentSaveRequest;
use App\Balance\Api\Response\BalanceCashTransferred;
use App\Balance\Application\AccrualReconciliation;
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
#[Route('/api/balance/accruals/transfer', name: 'api_balance_accruals_transfer', methods: ['POST'])]
final class TransferBalanceAccrualsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly AccrualReconciliation $accruals,
    ) {
    }

    #[OA\Post(summary: 'Передать документы ОПиУ на проведение, до 500 за раз', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Готово', content: new OA\JsonContent(ref: new Model(type: BalanceCashTransferred::class)))]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceCashTransferRequest::class)))]
    #[OA\Response(response: 409, description: 'balance_conflict — настройки или документы изменились')]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — причина отказа')]
    public function __invoke(#[MapRequestPayload(serializationContext: BalanceDocumentSaveRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] BalanceCashTransferRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json(new BalanceCashTransferred($this->accruals->transfer($companyId, $actor, $request->date, $request->digest)));
    }
}
