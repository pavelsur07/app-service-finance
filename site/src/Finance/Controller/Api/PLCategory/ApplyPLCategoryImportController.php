<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Finance\Api\Request\PLCategoryImportApplyRequest;
use App\Finance\Infrastructure\Http\PLCategoryImport;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories/import/apply', name: 'api_finance_pl_categories_import_apply', methods: ['POST'])]
final class ApplyPLCategoryImportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryImport $import,
    ) {
    }

    #[OA\Post(summary: 'Применить импорт дерева статей ОПиУ', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: PLCategoryImportApplyRequest::class)))]
    #[OA\Response(response: 200, description: 'Сколько статей записано', content: new OA\JsonContent(required: ['created', 'updated', 'unresolvedFormulaCodes'], properties: [
        new OA\Property(property: 'created', type: 'integer'),
        new OA\Property(property: 'updated', type: 'integer'),
        new OA\Property(property: 'unresolvedFormulaCodes', type: 'array', items: new OA\Items(type: 'string')),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи, доступа к компании-источнику или неверный CSRF')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — нет предпросмотра, дерево изменилось после него или импорт невозможен')]
    public function __invoke(#[CurrentUser] User $user, #[MapRequestPayload(validationFailedStatusCode: 422)] PLCategoryImportApplyRequest $request): JsonResponse
    {
        $result = $this->import->apply($this->activeCompany->getActiveCompany(), $user, $request);

        return $this->json(['created' => \count($result->created), 'updated' => \count($result->updated), 'unresolvedFormulaCodes' => $result->unresolvedFormulaCodes]);
    }
}
