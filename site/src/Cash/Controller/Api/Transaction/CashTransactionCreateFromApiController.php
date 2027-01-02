<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionCreateFromRequest;
use App\Cash\Application\Document\CreateDocumentFromTransactionAction;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Infrastructure\Query\CashRefundQuery;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Создать на основании»: документ ОПиУ из операции. Без полного маппинга статей — сначала
 * `needs_confirmation` с текстом, повтор с `confirmed: true` создаёт документ и ведёт на его правку.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/{id}/create-from', name: 'api_cash_transaction_create_from', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashTransactionCreateFromApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly CashRefundQuery $refunds,
        private readonly CreateDocumentFromTransactionAction $create,
    ) {
    }

    #[OA\Post(summary: 'Создать документ ОПиУ на основании операции', tags: ['Cash'])]
    #[OA\RequestBody(content: new OA\JsonContent(ref: new Model(type: CashTransactionCreateFromRequest::class)))]
    #[OA\Response(response: 200, description: 'Один из трёх ответов', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'needs_confirmation', type: 'boolean'),
        new OA\Property(property: 'warning_message', type: 'string'),
        new OA\Property(property: 'redirect', type: 'string'),
        new OA\Property(property: 'success', type: 'boolean'),
        new OA\Property(property: 'flash', type: 'string'),
        new OA\Property(property: 'document_id', description: 'Созданный документ', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'Документ создать нельзя: {error}')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashTransactionCreateFromRequest $request = new CashTransactionCreateFromRequest()): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        // Чужая и несуществующая операция неразличимы: 404 не раскрывает чужой id.
        $tx = $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();

        $links = $request->confirmed ? [] : $this->refunds->links($companyId, $id);
        if ([] !== $links) {
            return $this->json(['redirect' => 1 === count($links)
                ? $this->generateUrl('cash_refund_pl', ['id' => $links[0]['refund_id']])
                : $this->generateUrl('cash_transaction_show', ['id' => $id, '_fragment' => 'refunds'])]);
        }

        $result = ($this->create)($tx, $request->confirmed, $request->expenseMonth);
        if ($result->needsConfirmation) {
            return $this->json(['needs_confirmation' => true, 'warning_message' => $result->warningMessage]);
        }
        if ($result->hasViolation && null !== $result->documentId) {
            return $this->json(['redirect' => $this->generateUrl('document_edit', ['id' => $result->documentId]), 'document_id' => $result->documentId]);
        }

        return $this->json(['success' => true, 'flash' => 'Документ ОПиУ создан.', 'document_id' => $result->documentId]);
    }
}
