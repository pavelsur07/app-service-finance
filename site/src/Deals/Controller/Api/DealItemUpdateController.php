<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\UpdateItemRequest;
use App\Deals\Api\Response\DealCardResponse;
use App\Deals\Repository\DealRepository;
use App\Deals\Service\DealManager;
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

/** Правка позиции черновика. X-CSRF-Token проверяет DealsApiCsrfListener, отказы — DealsExceptionListener. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_WRITE)]
#[Route('/api/deals/{id}/items/{itemId}', name: 'api_deal_item_update', requirements: ['id' => Requirement::UUID, 'itemId' => Requirement::UUID], methods: ['PUT'])]
final class DealItemUpdateController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly DealRepository $deals,
        private readonly DealManager $manager,
    ) {
    }

    #[OA\Put(summary: 'Изменить позицию', tags: ['Deals'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: UpdateItemRequest::class)))]
    #[OA\Response(response: 200, description: 'Карточка сделки', content: new OA\JsonContent(ref: new Model(type: DealCardResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой сделки у компании')]
    #[OA\Response(response: 409, description: 'Статус сделки не допускает действия: {error: {code: invalid_state, message}}')]
    #[OA\Response(response: 422, description: 'Неверные данные: {error: {code: validation_failed, message, fields?}}')]
    public function __invoke(
        string $id,
        string $itemId,
        #[MapRequestPayload(validationFailedStatusCode: 422)] UpdateItemRequest $request,
        #[CurrentUser] User $user,
    ): JsonResponse {
        $company = $this->companyService->getActiveCompany();
        $deal = $this->deals->findOneByIdForCompany(Uuid::fromString($id), $company) ?? throw $this->createNotFoundException();
        $this->manager->updateItem($request->toCommand($itemId), $deal, $user, $company);

        return $this->json(DealCardResponse::fromDeal($deal)->toArray());
    }
}
