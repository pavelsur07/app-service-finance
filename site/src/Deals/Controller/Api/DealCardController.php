<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Deals\Api\Response\DealCardResponse;
use App\Deals\Repository\DealRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Карточка сделки для React-острова `deal-card`. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_READ)]
#[Route('/api/deals/{id}', name: 'api_deal_card', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class DealCardController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly DealRepository $deals,
    ) {
    }

    #[OA\Get(summary: 'Карточка сделки', tags: ['Deals'])]
    #[OA\Response(response: 200, description: 'Карточка сделки', content: new OA\JsonContent(ref: new Model(type: DealCardResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Сделки»')]
    #[OA\Response(response: 404, description: 'Нет такой сделки у компании')]
    public function __invoke(string $id): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $deal = $this->deals->findOneByIdForCompany(Uuid::fromString($id), $company) ?? throw $this->createNotFoundException();

        return $this->json(DealCardResponse::fromDeal($deal)->toArray());
    }
}
