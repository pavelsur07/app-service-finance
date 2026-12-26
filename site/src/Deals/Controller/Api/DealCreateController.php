<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\NewDealRequest;
use App\Deals\Service\DealManager;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Сохранение сделки. X-CSRF-Token проверяет DealsApiCsrfListener, отказы — DealsExceptionListener. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_WRITE)]
#[Route('/api/deals', name: 'api_deal_create', methods: ['POST'])]
final class DealCreateController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly DealManager $manager,
    ) {
    }

    #[OA\Post(summary: 'Создать сделку', tags: ['Deals'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: NewDealRequest::class)))]
    #[OA\Response(response: 200, description: 'Сделка', content: new OA\JsonContent(properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'number', type: 'string')]))]
    public function __invoke(
        #[MapRequestPayload(validationFailedStatusCode: 422)] NewDealRequest $request,
        #[CurrentUser] User $user,
        \App\Deals\Service\DealPlanning $planning,
    ): JsonResponse {
        $company = $this->companyService->getActiveCompany();
        $header = $request->toCommand();
        $deal = $this->manager->createDeal(new \App\Deals\Service\Request\CreateDealRequest(
            $header->type, $header->channel, $header->recognizedAt, title: $header->title, counterpartyId: $header->counterpartyId, id: strtolower($request->requestId)
        ), $user, $company, $request->terms ?? null, $planning);

        return $this->json(['id' => $deal->getId(), 'number' => $deal->getNumber()]);
    }
}
