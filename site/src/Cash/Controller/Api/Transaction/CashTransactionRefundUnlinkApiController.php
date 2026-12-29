<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Application\Transaction\LinkCashRefundAction;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Снимает связь возврата `{id}` с оплатой `{originalId}`, если её не защищает решение по ОПиУ или сторно.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/{id}/refunds/{originalId}', name: 'api_cash_transaction_refund_unlink', requirements: ['id' => Requirement::UUID, 'originalId' => Requirement::UUID], methods: ['DELETE'])]
final class CashTransactionRefundUnlinkApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly LinkCashRefundAction $link,
    ) {
    }

    #[OA\Delete(summary: 'Снять связь возврата с оплатой', tags: ['Cash'])]
    #[OA\Response(response: 204, description: 'Связь снята')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — связи нет, она защищена решением по ОПиУ или период закрыт')]
    public function __invoke(string $id, string $originalId): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();
        if (!($this->link)($companyId, $originalId, $id, false, '')) {
            throw new \DomainException('Проверьте решение по ОПиУ и закрытие периода. Связь не изменена.');
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
