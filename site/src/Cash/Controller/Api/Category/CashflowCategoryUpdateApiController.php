<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Request\CashflowCategoryFormRequest;
use App\Cash\Application\Category\SaveCashflowCategoryAction;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Http\CashflowCategoryForm;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка статьи. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-categories/{id}', name: 'api_cash_cashflow_categories_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class CashflowCategoryUpdateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categories,
        private readonly CashflowCategoryForm $form,
        private readonly SaveCashflowCategoryAction $save,
    ) {
    }

    #[OA\Put(summary: 'Изменить статью ДДС', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashflowCategoryFormRequest::class)))]
    #[OA\Response(response: 200, description: 'Сохранена', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой статьи у компании')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields (name, code, description, status, flowKind, sort, parent, plCategory); domain_rule_violated — глубина, изменившееся дерево, ключ повтора')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: CashflowCategoryFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashflowCategoryFormRequest $request): JsonResponse
    {
        if (null !== $request->id) {
            throw new \DomainException('Ключ повтора нужен только новой статье.');
        }
        $company = $this->companyService->getActiveCompany();
        $category = $this->categories->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();
        $form = $this->form->submit($company, $category, $request);
        if (!$form->isValid()) {
            return CashAutoRulePage::formErrorResponse($form);
        }
        ($this->save)($category);

        return $this->json(['id' => $id]);
    }
}
