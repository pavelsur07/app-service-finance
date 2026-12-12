<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Application\Transaction\DeleteCashTransactionAction;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Мягкое удаление операции (вкладка «Удалённые»). Повтор по уже удалённой — тот же 204.
 * Перевод и закрытый период — 422 с текстом правила.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/{id}', name: 'api_cash_transaction_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class CashTransactionDeleteApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly DeleteCashTransactionAction $delete,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Delete(summary: 'Удалить операцию ДДС', tags: ['Cash'])]
    #[OA\Response(response: 204, description: 'Удалена (или уже была удалена)')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'Перевод или закрытый период')]
    public function __invoke(string $id): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $tx = $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();
        if (!$tx->isDeleted()) {
            ($this->delete)($tx, $this->audit->getActorUserId());
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
