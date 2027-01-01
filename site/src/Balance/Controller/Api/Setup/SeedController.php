<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Setup;

use App\Balance\Application\SeedBalanceStructureAction;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/setup/seed', name: 'api_balance_setup_seed', methods: ['POST'])]
final readonly class SeedController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private SeedBalanceStructureAction $seed)
    {
    }

    #[OA\Post(summary: 'Создать типовую структуру', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Создать типовую структуру')]
    public function __invoke(): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return new JsonResponse(['created' => ($this->seed)($companyId, $actor)]);
    }
}
