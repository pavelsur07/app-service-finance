<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Request\PLCategoryFormRequest;
use App\Finance\Application\CreatePLCategoryAction;
use App\Finance\Entity\PLCategory;
use App\Finance\Infrastructure\Http\PLCategoryForm;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Создание статьи: повтор тех же данных с тем же id возвращает ту же статью, другие данные — 409. */
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories', name: 'api_finance_pl_categories_create', methods: ['POST'])]
final class CreatePLCategoryController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryForm $form,
        private readonly CreatePLCategoryAction $create,
    ) {
    }

    #[OA\Post(summary: 'Создать статью ОПиУ', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: PLCategoryFormRequest::class)))]
    #[OA\Response(response: 201, description: 'Создана (или уже была создана этим ключом)', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 409, description: 'pl_category_already_saved — статья с этим ключом записана с другими данными')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields; domain_rule_violated — нет ключа повтора, код или ключ занят')]
    public function __invoke(#[MapRequestPayload(serializationContext: PLCategoryFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] PLCategoryFormRequest $request): JsonResponse
    {
        if (null === $request->id) {
            throw new \DomainException('Нужен ключ повтора.');
        }
        $company = $this->activeCompany->getActiveCompany();
        $id = strtolower($request->id);
        $category = new PLCategory($id, $company);
        $form = $this->form->submit($company, $category, $request);
        // Проверка формы — до поиска записанной: параллельный повтор мог успеть записать статью, и её же код форма считает занятым.
        $valid = $form->isValid();
        $parsed = array_all(iterator_to_array($form), static fn (FormInterface $field): bool => $field->isSynchronized());
        if (!$this->create->isRepeat($category, $parsed)) {
            if (!$valid) {
                return PLCategoryForm::errorResponse($form);
            }
            ($this->create)($category);
        }

        return $this->json(['id' => $id], JsonResponse::HTTP_CREATED);
    }
}
