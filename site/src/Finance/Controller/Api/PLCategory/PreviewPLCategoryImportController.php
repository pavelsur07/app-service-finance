<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLCategoryImportPreview;
use App\Finance\Infrastructure\Http\PLCategoryImport;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Ничего не пишет. */
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-categories/import/preview', name: 'api_finance_pl_categories_import_preview', methods: ['GET'])]
final class PreviewPLCategoryImportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryImport $import,
    ) {
    }

    #[OA\Get(summary: 'Предпросмотр импорта из компании или базового шаблона', tags: ['Finance'])]
    #[OA\Parameter(name: 'source', in: 'query', required: true, schema: new OA\Schema(type: 'string', enum: ['company', 'template']))]
    #[OA\Parameter(name: 'sourceCompanyId', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'План в каждом доступном режиме', content: new OA\JsonContent(ref: new Model(type: PLCategoryImportPreview::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы» или к компании-источнику')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — импорт из этого источника невозможен')]
    public function __invoke(#[CurrentUser] User $user, #[MapQueryParameter] string $source = '', #[MapQueryParameter] string $sourceCompanyId = ''): JsonResponse
    {
        $target = $this->activeCompany->getActiveCompany();

        return $this->json(match ($source) {
            'template' => $this->import->previewTemplate($target),
            'company' => $this->import->previewCompany($target, $user, $sourceCompanyId),
            default => throw new \DomainException('Выберите источник.'),
        });
    }
}
