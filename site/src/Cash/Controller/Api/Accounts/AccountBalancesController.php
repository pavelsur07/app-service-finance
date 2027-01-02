<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Accounts;

use App\Cash\Api\Request\AccountBalancesPeriodRequest;
use App\Cash\Api\Response\AccountBalancesResponse;
use App\Cash\Application\Report\AccountBalancesReportBuilder;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/account-balances', name: 'api_cash_account_balances', methods: ['GET'])]
final class AccountBalancesController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AccountBalancesReportBuilder $report, private readonly \Psr\Clock\ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'Остатки и обороты счетов активной компании за период', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Счета и итоги по валютам', content: new OA\JsonContent(ref: new Model(type: AccountBalancesResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверный период: {error: {code: validation_failed, message, fields}}')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] AccountBalancesPeriodRequest $period): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $from = $period->fromDate();
        $to = $period->toDate();

        return $this->json((new AccountBalancesResponse(
            $from,
            $to,
            $company->getFinanceLockBefore() ?? $to->setDate((int) $to->format('Y'), 1, 1),
            $this->report->build($company, $from, $to), $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow')),
        ))->toArray());
    }
}
