<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Response\CashRefundPlResponse;
use App\Cash\Application\Service\Document\RefundPlReview;
use App\Cash\Exception\CashTransactionNotFoundException;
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
 * Как учесть возврат `{id}` в ОПиУ: оплата и возврат с документами, доступные решения и их влияние на прибыль.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transactions/{id}/refund-pl', name: 'api_cash_refund_pl', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashRefundPlApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly RefundPlReview $review,
    ) {
    }

    #[OA\Get(summary: 'Возврат в ОПиУ: данные для решения', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Данные для решения', content: new OA\JsonContent(ref: new Model(type: CashRefundPlResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — связи с оплатой нет, реквизиты или документы не сходятся, период закрыт')]
    public function __invoke(string $id): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();

        return $this->json(CashRefundPlResponse::fromPlan($this->review->plan($companyId, $id), $this->isGranted(ModuleAccess::FINANCE_WRITE))->toArray());
    }
}
