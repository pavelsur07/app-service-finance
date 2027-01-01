<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Account;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\PeriodChecks;
use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accounts/{id}/target', name: 'api_balance_account_target', methods: ['GET'])]
final readonly class ReadTargetController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private LedgerQuery $query, private PeriodChecks $periods)
    {
    }

    #[OA\Get(summary: 'Остаток на дату и версия журнала', tags: ['Balance'])]
    #[OA\Parameter(name: 'date', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Response(response: 200, description: 'Остаток в минорных единицах и journalVersion')]
    public function __invoke(string $id, Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->access->actor($companyId, 'prepare');
        $today = CashPostingSettings::today();
        $date = $request->query->getString('date', $today);

        return $this->query->snapshot(function () use ($companyId, $id, $date, $today): JsonResponse {
            $id = (string) $this->query->account($companyId, $id)['id'];
            $book = $this->query->book($companyId);
            if (!$book || !$book['initialized']) {
                return new JsonResponse(['initialized' => false]);
            }
            $last = $this->periods->lastClosed($companyId);
            if ($date < $book['start_date'] || $date > $today || (null !== $last && substr($date, 0, 7).'-01' <= $last)) {
                throw new BalanceFieldsException(['date' => 'Выберите дату в открытом периоде от начала учёта до сегодня.']);
            }
            $rows = $this->query->statement($companyId, $date, $date)['accounts'];

            return new JsonResponse(['initialized' => true, 'balance' => array_column($rows, 'closing', 'id')[$id], 'journalVersion' => (int) $book['version']]);
        });
    }
}
