<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Access;

use App\Balance\Application\GrantBalanceAccessAction;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Company\Facade\CompanyFacade;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/access', name: 'api_balance_access', methods: ['GET'])]
final readonly class ReadAccessController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private LedgerQuery $query, private CompanyFacade $companies)
    {
    }

    #[OA\Get(summary: 'Участники и права Баланса', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Участники и права Баланса')]
    public function __invoke(): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        $configured = null !== $this->query->book($companyId);
        $members = [];
        if ($configured) {
            $users = array_column($this->companies->listMembers($companyId), 'label', 'id');
            $writes = $this->companies->memberFinancialWrites($companyId);
            $grants = array_column($this->query->grants($companyId), null, 'user_id');
            $former = $this->companies->userEmails(array_keys(array_diff_key($grants, $users)));
            foreach (array_unique([...array_keys($users), ...array_keys($grants)]) as $id) {
                $owner = $id === $actor;
                $rights = GrantBalanceAccessAction::rights($grants[$id] ?? []);
                if ($owner) {
                    $rights = array_fill_keys(array_keys($rights), true);
                }
                if (!isset($users[$id]) && !in_array(true, $rights, true)) {
                    continue;
                }
                $members[] = compact('id', 'owner', 'rights') + ['email' => $users[$id] ?? $former[$id] ?? 'Бывший участник', 'former' => !isset($users[$id]), 'write' => $owner || ($writes[$id] ?? false), 'history' => isset($grants[$id])];
            }
        }

        return new JsonResponse(compact('configured', 'members'));
    }
}
