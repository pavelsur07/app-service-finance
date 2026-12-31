<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Request\PLCategoryFormRequest;
use App\Finance\Application\SavePLCategoryAction;
use App\Finance\Infrastructure\Http\PLCategoryForm;
use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка статьи; смена движения пересчитывает ОПиУ по документам статьи той же транзакцией. */
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories/{id}', name: 'api_finance_pl_categories_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class UpdatePLCategoryController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryRepository $categories,
        private readonly PLCategoryForm $form,
        private readonly SavePLCategoryAction $save,
    ) {
    }

    #[OA\Put(summary: 'Изменить статью ОПиУ', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: PLCategoryFormRequest::class)))]
    #[OA\Response(response: 200, description: 'Сохранена', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Статья не найдена')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields; domain_rule_violated — смена движения при документах в закрытом периоде или без курса валюты')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: PLCategoryFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] PLCategoryFormRequest $request): JsonResponse
    {
        if (null !== $request->id) {
            throw new \DomainException('Ключ повтора нужен только новой статье.');
        }
        $company = $this->activeCompany->getActiveCompany();
        $category = $this->categories->findOneForCompany($id, (string) $company->getId()) ?? throw $this->createNotFoundException();
        if (null === $request->sortOrder) {
            return $this->json(['error' => ['code' => 'validation_failed', 'message' => 'Проверьте поля формы.', 'fields' => ['sortOrder' => 'Введите целое число.']]], 422);
        }
        $initialFlow = $category->getFlow();
        $form = $this->form->submit($company, $category, $request, $category);
        if (!$form->isValid()) {
            return PLCategoryForm::errorResponse($form);
        }
        ($this->save)($category, $initialFlow);

        return $this->json(['id' => $id]);
    }
}
