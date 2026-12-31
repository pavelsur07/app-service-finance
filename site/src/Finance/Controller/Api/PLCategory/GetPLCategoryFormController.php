<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLCategoryFormOptions;
use App\Finance\Infrastructure\Http\PLCategoryForm;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-categories/form', name: 'api_finance_pl_categories_form', methods: ['GET'])]
final class GetPLCategoryFormController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryForm $form,
    ) {
    }

    #[OA\Get(summary: 'Варианты полей новой статьи ОПиУ', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Возможные родители и коды для формулы', content: new OA\JsonContent(ref: new Model(type: PLCategoryFormOptions::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(#[MapQueryParameter] string $parent = ''): JsonResponse
    {
        return $this->json($this->form->newOptions($this->activeCompany->getActiveCompany(), $parent));
    }
}
