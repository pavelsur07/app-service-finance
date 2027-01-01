<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Article;

use App\Balance\Application\BalanceStructureService;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/articles/{id}/delete', name: 'api_balance_articles_delete', methods: ['POST'])]
final readonly class DeleteArticleController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private BalanceStructureService $structure)
    {
    }

    #[OA\Post(summary: 'Удалить статью', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Удалить статью')]
    public function __invoke(string $id): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');
        $this->structure->deleteCategory($companyId, $actor, $id);

        return new JsonResponse(['deleted' => true]);
    }
}
