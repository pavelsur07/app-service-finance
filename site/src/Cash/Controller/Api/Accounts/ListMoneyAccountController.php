<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Accounts;

use App\Cash\Api\Response\MoneyAccountsResponse;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/accounts', name: 'api_cash_accounts_list', methods: ['GET'])]
final class ListMoneyAccountController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $companyService,
        private readonly \App\Cash\Repository\Accounts\MoneyAccountRepository $accounts,
        private readonly \App\Cash\Application\Service\Accounts\AccountBalanceProvider $balances,
        private readonly \Psr\Clock\ClockInterface $clock,
    ) {
    }

    #[OA\Response(response: 200, description: 'Счета и кассы', content: new OA\JsonContent(ref: new Model(type: MoneyAccountsResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет прав или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Счёт не найден')]
    #[OA\Response(response: 422, description: 'Ошибка ввода или отказ в закрытии (account_not_empty, account_bank_connected)')]
    #[OA\Parameter(name: 'q', description: 'Поиск для итогов', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'closed', description: 'Итоги закрытых счетов', in: 'query', schema: new OA\Schema(type: 'boolean'))]
    public function __invoke(\Symfony\Component\HttpFoundation\Request $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'));
        $accounts = $this->accounts->findBy(['company' => $company], ['name' => 'ASC']);
        $ids = array_map(static fn ($account): string => (string) $account->getId(), $accounts);

        return $this->json((new MoneyAccountsResponse($today->format('Y-m-d'), $accounts, $this->balances->getClosingBalancesUpToDate($company, $today, $ids), trim($request->query->getString('q')), $request->query->getBoolean('closed')))->toArray());
    }
}
