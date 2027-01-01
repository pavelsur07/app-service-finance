<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Access;

use App\Balance\Application\GrantBalanceAccessAction;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/access', name: 'api_balance_access_save', methods: ['POST'])]
final readonly class SaveAccessController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private GrantBalanceAccessAction $grant)
    {
    }

    #[OA\Post(summary: 'Сохранить изменённые права', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'changes', type: 'array', items: new OA\Items(type: 'object', properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'before', type: 'object'), new OA\Property(property: 'after', type: 'object')]))]))]
    #[OA\Response(response: 200, description: 'Сохранить изменённые права')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        $changes = $request->getPayload()->all()['changes'] ?? null;
        if (!is_array($changes) || !array_is_list($changes) || !$changes) {
            throw new BalanceLedgerException('Укажите изменения прав.');
        }
        $this->grant->batch($companyId, $actor, $changes);

        return new JsonResponse(['saved' => true]);
    }
}
