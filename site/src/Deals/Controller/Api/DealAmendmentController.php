<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\AmendDealRequest;
use App\Deals\Api\Response\DealCardResponse;
use App\Deals\Repository\DealRepository;
use App\Deals\Service\DealManager;
use App\Deals\Service\DealPlanning;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Дополнительное соглашение. X-CSRF-Token проверяет DealsApiCsrfListener, отказы — DealsExceptionListener. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_WRITE)]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/deals/{id}/amendments', name: 'api_deal_amendment', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class DealAmendmentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly DealRepository $deals,
        private readonly DealManager $manager,
    ) {
    }

    #[OA\Post(summary: 'Провести подписанное дополнительное соглашение', tags: ['Deals'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: AmendDealRequest::class)))]
    #[OA\Response(response: 200, description: 'Карточка сделки', content: new OA\JsonContent(ref: new Model(type: DealCardResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой сделки у компании')]
    #[OA\Response(response: 409, description: 'Статус сделки не допускает действия: {error: {code: invalid_state, message}}')]
    #[OA\Response(response: 422, description: 'Неверные данные: {error: {code: validation_failed, message, fields?}}')]
    public function __invoke(
        string $id,
        #[MapRequestPayload(validationFailedStatusCode: 422)] AmendDealRequest $request,
        #[CurrentUser] User $user,
        DealPlanning $planning,
    ): JsonResponse {
        $company = $this->companyService->getActiveCompany();
        $deal = $this->deals->findOneByIdForCompany(Uuid::fromString($id), $company) ?? throw $this->createNotFoundException();
        $this->manager->planningChange($deal, $user, $company, $request, $planning);

        return $this->json(DealCardResponse::fromDeal($deal)->toArray());
    }
}
