<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\SetChargeTypeCategoryRequest;
use App\Deals\Repository\ChargeTypeRepository;
use App\Deals\Service\ChargeTypeManager;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Статья прямых расходов. X-CSRF-Token проверяет DealsApiCsrfListener. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_WRITE)]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/deals/charge-types/{id}/category', name: 'api_deal_charge_type_category', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class ChargeTypeCategoryController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ChargeTypeRepository $chargeTypes,
        private readonly ChargeTypeManager $manager,
    ) {
    }

    #[OA\Post(summary: 'Настроить статью расходов', tags: ['Deals'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SetChargeTypeCategoryRequest::class)))]
    #[OA\Response(response: 204, description: 'Состояние записано')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'Настройка изменилась')]
    #[OA\Response(response: 404, description: 'Нет такого типа у компании')]
    #[OA\Response(response: 422, description: 'Статья недоступна')]
    public function __invoke(
        string $id,
        #[MapRequestPayload(validationFailedStatusCode: 422)] SetChargeTypeCategoryRequest $request,
        \App\Deals\Service\DealSales $sales,
        \App\Finance\Facade\FinanceFacade $finance,
        #[CurrentUser] User $user,
    ): Response {
        $company = $this->companyService->getActiveCompany();
        if (null === $this->chargeTypes->findOneByIdForCompany($id, $company)) {
            throw $this->createNotFoundException();
        }
        $this->manager->setCategory($id, $request, $user, $company, $sales, $finance);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
