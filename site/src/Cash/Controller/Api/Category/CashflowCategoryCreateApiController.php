<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Request\CashflowCategoryFormRequest;
use App\Cash\Application\Category\SaveCashflowCategoryAction;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Exception\CashflowCategoryAlreadySavedException;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Http\CashflowCategoryForm;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Company\Security\ModuleAccess;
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
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-categories', name: 'api_cash_cashflow_categories_create', methods: ['POST'])]
final class CashflowCategoryCreateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categories,
        private readonly CashflowCategoryForm $form,
        private readonly SaveCashflowCategoryAction $save,
    ) {
    }

    #[OA\Post(summary: 'Создать статью ДДС', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashflowCategoryFormRequest::class)))]
    #[OA\Response(response: 201, description: 'Создана (или уже была создана этим ключом)', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'cashflow_category_already_saved — статья с этим ключом записана с другими данными')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields (name, code, description, status, flowKind, sort, parent, plCategory); domain_rule_violated — глубина, изменившееся дерево, ключ повтора')]
    public function __invoke(#[MapRequestPayload(serializationContext: CashflowCategoryFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashflowCategoryFormRequest $request): JsonResponse
    {
        if (null === $request->id) {
            throw new \DomainException('Нужен ключ повтора.');
        }
        $company = $this->companyService->getActiveCompany();
        $id = strtolower($request->id);
        $category = $this->save->createDraft($company, $id);
        $form = $this->form->submit($company, $category, $request);
        // Поиск записанной — после проверки формы: свой же код она считает занятым, а параллельный повтор мог успеть записать статью.
        $valid = $form->isValid();
        if (!$this->isRepeat($company, $category, $form)) {
            if (!$valid) {
                return CashAutoRulePage::formErrorResponse($form);
            }
            try {
                ($this->save)($category);
            } catch (\DomainException $refusal) {
                // Параллельный повтор записал статью, пока этот ждал блокировку дерева.
                if (!$this->isRepeat($company, $category, $form)) {
                    throw $refusal;
                }
            }
        }

        return $this->json(['id' => $id], JsonResponse::HTTP_CREATED);
    }

    /**
     * Статья с этим ключом уже записана с теми же данными; с другими — отказ.
     *
     * @param FormInterface<CashflowCategory> $form
     */
    private function isRepeat(Company $company, CashflowCategory $category, FormInterface $form): bool
    {
        $saved = $this->categories->findOneByIdAndCompanyId((string) $category->getId(), (string) $company->getId());
        if (null === $saved) {
            return false;
        }
        // Неразобранное поле в статью не попало: сравнение содержимого его не заметит.
        $parsed = array_all(iterator_to_array($form), static fn (FormInterface $field): bool => $field->isSynchronized());
        if (!$parsed || !$category->hasSameContent($saved)) {
            throw CashflowCategoryAlreadySavedException::named($saved->getName());
        }

        return true;
    }
}
