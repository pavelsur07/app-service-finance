<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\SetChargeTypeActiveRequest;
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

/** Включение и отключение типа расходов. X-CSRF-Token проверяет DealsApiCsrfListener. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_WRITE)]
#[Route('/api/deals/charge-types/{id}/active', name: 'api_deal_charge_type_active', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class ChargeTypeActiveController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ChargeTypeRepository $chargeTypes,
        private readonly ChargeTypeManager $manager,
    ) {
    }

    #[OA\Post(summary: 'Включить или отключить тип расходов', tags: ['Deals'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SetChargeTypeActiveRequest::class)))]
    #[OA\Response(response: 204, description: 'Состояние записано')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такого типа у компании')]
    #[OA\Response(response: 422, description: 'Нет поля active')]
    public function __invoke(
        string $id,
        #[MapRequestPayload(validationFailedStatusCode: 422)] SetChargeTypeActiveRequest $request,
        #[CurrentUser] User $user,
    ): Response {
        $company = $this->companyService->getActiveCompany();
        if (null === $this->chargeTypes->findOneByIdForCompany($id, $company)) {
            throw $this->createNotFoundException();
        }
        $this->manager->setActive($id, $request->active, $user, $company);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
