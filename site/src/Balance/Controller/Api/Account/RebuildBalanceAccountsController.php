<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Account;

use App\Balance\Api\Request\BalanceRebuildRequest;
use App\Balance\Application\BalanceLedgerService;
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
#[Route('/api/balance/accounts/rebuild', name: 'api_balance_accounts_rebuild', methods: ['POST'])]
final class RebuildBalanceAccountsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly BalanceLedgerService $ledger,
    ) {
    }

    #[OA\Post(summary: 'Восстановить остатки счетов из журнала', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceRebuildRequest::class)))]
    #[OA\Response(response: 200, description: 'Остатки сверены', content: new OA\JsonContent(required: ['accounts'], properties: [new OA\Property(property: 'accounts', type: 'integer')]))]
    #[OA\Response(response: 409, description: 'Журнал не прошёл сверку')]
    #[OA\Response(response: 422, description: 'Не указано основание')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] BalanceRebuildRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json(['accounts' => $this->ledger->rebuildCurrentStates($companyId, $actor, $request->reason)]);
    }
}
