<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Accrual;

use App\Balance\Api\Response\BalanceAccrualTransfer;
use App\Balance\Application\AccrualView;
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
#[Route('/api/balance/accruals/transfer', name: 'api_balance_accruals_transfer_preview', methods: ['GET'])]
final class GetBalanceAccrualTransferController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly AccrualView $accruals,
    ) {
    }

    #[OA\Get(summary: 'Сверка документов ОПиУ с проводками без записи', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Готово', content: new OA\JsonContent(ref: new Model(type: BalanceAccrualTransfer::class)))]
    #[OA\Parameter(name: 'through', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — причина отказа')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->access->actor($companyId, 'manage');

        return $this->json($this->accruals->transfer($companyId, $request->query->getString('through')));
    }
}
