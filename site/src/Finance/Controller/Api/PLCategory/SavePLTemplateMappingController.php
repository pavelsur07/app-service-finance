<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Request\PLTemplateMappingRequest;
use App\Finance\Application\Action\BindPLCategoriesToTemplateAction;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories/import/template-mapping', name: 'api_finance_pl_categories_template_mapping_save', methods: ['POST'])]
final class SavePLTemplateMappingController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BindPLCategoriesToTemplateAction $bind,
    ) {
    }

    #[OA\Post(summary: 'Присвоить своим статьям коды шаблона', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: PLTemplateMappingRequest::class)))]
    #[OA\Response(response: 200, description: 'Сколько статей сопоставлено', content: new OA\JsonContent(required: ['bound'], properties: [new OA\Property(property: 'bound', type: 'integer')]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — сопоставление отклонено целиком; validation_failed — ничего не выбрано')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] PLTemplateMappingRequest $request): JsonResponse
    {
        return $this->json(['bound' => ($this->bind)((string) $this->activeCompany->getActiveCompany()->getId(), $request->map)]);
    }
}
