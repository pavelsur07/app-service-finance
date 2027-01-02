<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Accounts;

use App\Cash\Api\Request\AccountBalancesPeriodRequest;
use App\Cash\Api\Response\AccountDailyBalancesResponse;
use App\Cash\Domain\Identifier\CanonicalUuid;
use App\Cash\Infrastructure\Query\CashReportQuery;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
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
#[Route('/api/cash/account-balances/{id}/daily', name: 'api_cash_account_balances_daily', methods: ['GET'])]
final class AccountDailyBalancesController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly MoneyAccountRepository $accounts,
        private readonly CashReportQuery $query,
        private readonly \App\Cash\Repository\Accounts\MoneyAccountDailyBalanceRepository $balances,
    ) {
    }

    #[OA\Response(response: 200, description: 'Остатки по дням и реквизиты счёта', content: new OA\JsonContent(ref: new Model(type: AccountDailyBalancesResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа')]
    #[OA\Response(response: 404, description: 'Счёт не найден')]
    #[OA\Response(response: 422, description: 'Неверный период')]
    public function __invoke(string $id, #[MapQueryString(validationFailedStatusCode: 422)] AccountBalancesPeriodRequest $period): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $account = CanonicalUuid::isValid($id) ? $this->accounts->findOneByIdAndCompanyId($id, $companyId) : null;
        if (null === $account) {
            throw $this->createNotFoundException();
        }
        $start = max($period->fromDate(), $account->getOpeningBalanceDate());
        $previous = $this->balances->findLatestClosingBalanceOnOrBefore($account->getCompany(), $account, $start->modify('-1 day'), $account->getOpeningBalanceDate());
        $days = $this->query->listDailyBalances($companyId, $period->fromDate(), $period->toDate(), [$id]);

        return $this->json((new AccountDailyBalancesResponse($account, $days, $start, $period->toDate(), $previous ?? '0.00'))->toArray());
    }
}
