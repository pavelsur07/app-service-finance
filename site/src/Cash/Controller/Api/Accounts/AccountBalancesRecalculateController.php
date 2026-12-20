<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Accounts;

use App\Cash\Api\Request\AccountBalancesPeriodRequest;
use App\Cash\Application\Accounts\RecalculateAccountBalancesAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/account-balances/recalculate', name: 'api_cash_account_balances_recalculate', methods: ['POST'])]
final class AccountBalancesRecalculateController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly RecalculateAccountBalancesAction $recalculate,
    ) {
    }

    #[OA\Post(summary: 'Пересчитать ежедневные остатки всех счетов активной компании', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: AccountBalancesPeriodRequest::class)))]
    #[OA\Response(response: 204, description: 'Остатки пересчитаны')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'Неверный период или дата начального остатка счёта в будущем')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] AccountBalancesPeriodRequest $period): Response
    {
        ($this->recalculate)($this->companyService->getActiveCompany(), $period->fromDate(), $period->toDate());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
