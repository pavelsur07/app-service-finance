<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Account;

use App\Balance\Api\Response\BalanceAccountList;
use App\Balance\Api\Response\BalanceAccountRow;
use App\Balance\Api\Response\BalanceArticleRow;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accounts', name: 'api_balance_accounts_list', methods: ['GET'])]
final class ListBalanceAccountsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Счета учёта с остатками и дерево статей', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Все счета компании, включая архивные', content: new OA\JsonContent(ref: new Model(type: BalanceAccountList::class)))]
    public function __invoke(): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $permissions = $this->access->permissions($companyId);
        $currency = (string) ($this->query->book($companyId)['currency'] ?? 'RUB');

        return $this->json(new BalanceAccountList(
            (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d'),
            $currency,
            Currencies::getFractionDigits($currency),
            ['manage' => $permissions['manage'], 'prepare' => $permissions['prepare']],
            array_map(BalanceArticleRow::of(...), $this->query->categories($companyId)),
            array_map(BalanceAccountRow::of(...), $this->query->accounts($companyId, withUsage: true)),
        ));
    }
}
