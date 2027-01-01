<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Accrual;

use App\Balance\Api\Response\BalanceAccrualView;
use App\Balance\Application\AccrualView;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accruals', name: 'api_balance_accruals', methods: ['GET'])]
final class GetBalanceAccrualsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly AccrualView $accruals,
    ) {
    }

    #[OA\Get(summary: 'Начисления ОПиУ: состояние и правила', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Готово', content: new OA\JsonContent(ref: new Model(type: BalanceAccrualView::class)))]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — причина отказа')]
    public function __invoke(): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json($this->accruals->view($companyId, $actor));
    }
}
