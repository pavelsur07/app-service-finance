<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashRefundPlDecisionRequest;
use App\Cash\Application\Document\DecideRefundPlAction;
use App\Cash\Exception\CashDocumentOperationException;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Finance\Exception\DocumentForeignReferenceException;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Решение по возврату в ОПиУ. Повтор принятого решения — без изменений, новых документов нет.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/{id}/refund-pl', name: 'api_cash_refund_pl_decide', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashRefundPlDecideApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly DecideRefundPlAction $decide,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[OA\Post(summary: 'Учесть возврат в ОПиУ', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashRefundPlDecisionRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранено')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — данные изменились (версия устарела), решение недоступно, период закрыт; cash_document_operation_not_allowed — справочник другой компании')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashRefundPlDecisionRequest $request, #[CurrentUser] User $user): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();
        try {
            ($this->decide)($companyId, $id, (string) $user->getId(), $request->choice, $request->version);
        } catch (DocumentForeignReferenceException $e) {
            // Испорченные данные — инцидент: документ не создан, чинят справочники.
            $this->logger->error('Refund document refused: foreign reference', ['companyId' => $companyId, 'cashTransactionId' => $id, 'reference' => $e->getReference(), 'referenceId' => $e->getReferenceId()]);
            throw new CashDocumentOperationException('Проверьте принадлежность справочников операции к компании.', $e);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
