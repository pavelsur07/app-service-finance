<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Request\CashflowGroupCodeRequest;
use App\Cash\Application\Category\BindCashflowCategoryGroupCodeAction;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Ручная привязка статьи к коду эталона группы. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-categories/{id}/group-code', name: 'api_cash_cashflow_categories_group_code', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashflowGroupCodeBindApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categories,
        private readonly BindCashflowCategoryGroupCodeAction $bind,
    ) {
    }

    #[OA\Post(summary: 'Привязать статью ДДС к эталону группы', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashflowGroupCodeRequest::class)))]
    #[OA\Response(response: 204, description: 'Код назначен')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой статьи у компании')]
    #[OA\Response(response: 422, description: 'cashflow_group_code_refused — код занят, неизвестен или у статьи уже есть код')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashflowGroupCodeRequest $request): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $this->categories->findOneByIdAndCompanyId($id, $companyId) ?? throw $this->createNotFoundException();
        ($this->bind)($companyId, $id, $request->code);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
