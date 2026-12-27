<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashAssignmentQueueRequest;
use App\Cash\Api\Request\CashTransactionListRequest;
use App\Cash\Api\Response\CashAssignmentQueueResponse;
use App\Cash\Infrastructure\Query\CashAssignmentQueueQuery;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Очередь разнесения: сводка, группы и строки по фильтрам списка операций. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/assignment-queue', name: 'api_cash_assignment_queue', methods: ['GET'])]
final class CashAssignmentQueueController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAssignmentQueueQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Операции ДДС, которым нужна статья', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Сводка и страница очереди', content: new OA\JsonContent(ref: new Model(type: CashAssignmentQueueResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверные фильтры')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] CashTransactionListRequest $filters = new CashTransactionListRequest(),
        #[MapQueryString(validationFailedStatusCode: 422)] CashAssignmentQueueRequest $queue = new CashAssignmentQueueRequest(),
    ): JsonResponse {
        return $this->json($this->query->page($this->companyService->getActiveCompany(), $filters->filters(), $queue, $filters->page, $filters->limit));
    }
}
