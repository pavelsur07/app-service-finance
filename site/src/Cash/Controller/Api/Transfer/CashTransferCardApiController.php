<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transfer;

use App\Cash\Api\Response\CashTransferCardResponse;
use App\Cash\Exception\CashTransferNotFoundException;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Карточка перевода, в том числе удалённого. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transfers/{id}', name: 'api_cash_transfer_card', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashTransferCardApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransferRepository $transfers,
    ) {
    }

    #[OA\Get(summary: 'Перевод между счетами', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Перевод', content: new OA\JsonContent(ref: new Model(type: CashTransferCardResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет такого перевода у компании')]
    public function __invoke(string $id): JsonResponse
    {
        $transfer = $this->transfers->findOneDetailedByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId())
            ?? throw new CashTransferNotFoundException();

        return $this->json((new CashTransferCardResponse($transfer, $this->isGranted(ModuleAccess::FINANCE_WRITE)))->toArray());
    }
}
