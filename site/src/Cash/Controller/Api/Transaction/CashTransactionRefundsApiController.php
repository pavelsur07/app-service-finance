<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Response\CashTransactionRefundsResponse;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Http\CashTransactionPage;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Возвраты операции: подтверждённые связи либо оплаты, подходящие этой операции как возврату.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transactions/{id}/refunds', name: 'api_cash_transaction_refunds', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashTransactionRefundsApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly CashTransferRepository $transfers,
        private readonly CashTransactionPage $page,
    ) {
    }

    #[OA\Get(summary: 'Возвраты операции ДДС', tags: ['Cash'])]
    #[OA\Parameter(name: 'page', description: 'Страница подбора оплат', in: 'query', schema: new OA\Schema(type: 'integer', default: 1, minimum: 1))]
    #[OA\Response(response: 200, description: 'Связи и подбор', content: new OA\JsonContent(ref: new Model(type: CashTransactionRefundsResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    public function __invoke(string $id, Request $request): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $tx = $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();
        $section = $this->page->refundSection($tx, $request->query->getInt('page', 1), $this->transfers->findOneByTransactionAndCompanyId($tx, $companyId));

        return $this->json(CashTransactionRefundsResponse::fromSection($tx, $section)->toArray());
    }
}
