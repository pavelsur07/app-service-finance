<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLCategoryImportOptions;
use App\Finance\Infrastructure\Http\PLCategoryImport;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-categories/import', name: 'api_finance_pl_categories_import', methods: ['GET'])]
final class GetPLCategoryImportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryImport $import,
    ) {
    }

    #[OA\Get(summary: 'Источники импорта дерева статей ОПиУ', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Компании-источники и происхождение дерева', content: new OA\JsonContent(ref: new Model(type: PLCategoryImportOptions::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->import->options($this->activeCompany->getActiveCompany(), $user));
    }
}
