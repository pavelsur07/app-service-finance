<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Response\CashTransactionCardResponse;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Infrastructure\Query\CashTransactionCardQuery;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Карточка операции: реквизиты, разбивка, документы ОПиУ, остаток к разнесению и доступные действия.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transactions/{id}', name: 'api_cash_transaction_card', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashTransactionCardApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly CashTransactionCardQuery $card,
    ) {
    }

    #[OA\Get(summary: 'Карточка операции ДДС', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Карточка', content: new OA\JsonContent(ref: new Model(type: CashTransactionCardResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    public function __invoke(string $id): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $tx = $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();

        return $this->json($this->card->card($tx, $this->isGranted(ModuleAccess::FINANCE_WRITE))->toArray());
    }
}
